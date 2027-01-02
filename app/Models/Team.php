<?php

namespace App\Models;

use App\Services\TeamInboundAssistantPolicy;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppCustomerServiceWindow;
use App\Support\WhatsAppDriver;
use App\Traits\HasEmailLimits;
use App\Traits\HasProspectLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Cashier\Billable;
use Laravel\Jetstream\Events\TeamCreated;
use Laravel\Jetstream\Events\TeamDeleted;
use Laravel\Jetstream\Events\TeamUpdated;
use Laravel\Jetstream\Jetstream;
use Laravel\Jetstream\Team as JetstreamTeam;

class Team extends JetstreamTeam
{
    use Billable, HasEmailLimits, HasFactory, HasProspectLimits;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'personal_team' => 'boolean',
    ];

    /**
     * Get the team that owns the subscription (for Cashier)
     */
    public function stripeEmail()
    {
        return $this->owner->email ?? null;
    }

    /**
     * Get all of the subscriptions for the team.
     */
    public function subscriptions()
    {
        return $this->hasMany(\App\Models\Subscription::class, 'team_id')->orderByDesc('created_at');
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'personal_team',
        'user_id',
        'stripe_id',
        'referred_by',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => TeamCreated::class,
        'updated' => TeamUpdated::class,
        'deleted' => TeamDeleted::class,
    ];

    public function whatsappTargets(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'team_whatsapp_shares', 'source_team_id', 'target_team_id')
            ->withPivot(['shared_by', 'line_number'])->withTimestamps();
    }

    public function shareableWhatsAppNumber(): ?string
    {
        if (! $this->usesLocalWhatsApp())
        {
            return null;
        }

        return preg_replace('/\D/', '', (string) $this->getSetting('whatsapp_from')) ?: null;
    }

    public function sharesWhatsAppAlways(): bool
    {
        return filter_var($this->getSetting('whatsapp_share_always', '1'), FILTER_VALIDATE_BOOLEAN);
    }

    public function eligibleWhatsAppTargets(): Builder
    {
        return self::query()->whereKeyNot($this->id)
            ->where(function (Builder $query): void
            {
                $query->where('user_id', $this->user_id)
                    ->orWhereHas('users', fn (Builder $members) => $members->whereKey($this->user_id)->where('team_user.role', '!=', 'client'));
            });
    }

    public function hasActiveWhatsAppTarget(string $number): bool
    {
        return $this->shareableWhatsAppNumber() === $number
            && $this->whatsappTargets()
                ->wherePivot('line_number', $number)
                ->wherePivot('shared_by', $this->user_id)
                ->whereIn('teams.id', $this->eligibleWhatsAppTargets()->select('teams.id'))
                ->exists();
    }

    public function canReadSharedWhatsApp(User $user): bool
    {
        return $user->ownsTeam($this) || $this->users()->whereKey($user->id)->wherePivot('role', '!=', 'client')->exists();
    }

    /** @return Collection<int, string> */
    public function sharedWhatsAppPeers(): Collection
    {
        $number = $this->pivot->line_number;
        if ($this->sharesWhatsAppAlways())
        {
            return $this->sharedWhatsAppPeersWithoutBlacklist($this->whatsAppLinePeers($number));
        }

        $gateway = new LocalWhatsAppGateway($this->getWhatsAppServiceBaseUrl(), config('whatsapp.local.webhook_secret'), $this->id);
        $absence = $gateway->profileDirective($number)['absence'] ?? null;
        if ($absence === null)
        {
            return collect();
        }

        $messages = Conversation::query()->where('channel', 'whatsapp')->where('direction', 'inbound')
            ->where('to', $number)->whereNull('deleted_at')->where('status', '!=', 'deleted');
        if ($messages->getConnection()->getDriverName() === 'pgsql')
        {
            $messages->whereRaw("(metadata::jsonb->>'whatsapp_absence') = ?", [$absence]);
        } else
        {
            $messages->where('metadata->whatsapp_absence', $absence);
        }

        return $this->sharedWhatsAppPeersWithoutBlacklist($messages->distinct()->pluck('from'));
    }

    /**
     * Shared inboxes keep the source team's WhatsApp blocklist.
     *
     * @param  Collection<int, mixed>  $peers
     * @return Collection<int, string>
     */
    private function sharedWhatsAppPeersWithoutBlacklist(Collection $peers): Collection
    {
        $policy = app(TeamInboundAssistantPolicy::class);

        return $peers
            ->reject(fn ($peer): bool => $policy->isBlacklistedWhatsAppPhone($this, (string) $peer))
            ->map(fn ($peer): string => (string) $peer)
            ->values();
    }

    /** @return Collection<int, string> */
    private function whatsAppLinePeers(string $number): Collection
    {
        $inbound = Conversation::query()->where('channel', 'whatsapp')->where('direction', 'inbound')
            ->where('to', $number)->whereNull('deleted_at')->where('status', '!=', 'deleted')
            ->distinct()->pluck('from');
        $outbound = Conversation::query()->where('channel', 'whatsapp')->where('direction', 'outbound')
            ->where('from', $number)->whereNull('deleted_at')->where('status', '!=', 'deleted')
            ->distinct()->pluck('to');

        return $inbound->merge($outbound)->filter(fn ($peer): bool => ctype_digit((string) $peer))->unique()->values();
    }

    public function sharedWhatsAppLines(): Collection
    {
        $members = $this->users()->wherePivot('role', '!=', 'client')->select('users.id');

        return $this->belongsToMany(self::class, 'team_whatsapp_shares', 'target_team_id', 'source_team_id')
            ->withPivot('line_number')
            ->whereColumn('team_whatsapp_shares.shared_by', 'teams.user_id')
            ->where(fn (Builder $query) => $query->where('teams.user_id', $this->user_id)->orWhereIn('teams.user_id', $members))
            ->with(['settings' => fn ($query) => $query->whereIn('key', ['whatsapp_from', 'whatsapp_driver', 'whatsapp_service_url', 'whatsapp_share_always', 'assistant_whatsapp_blacklist_numbers'])])
            ->get()->filter(fn (self $source): bool => $source->shareableWhatsAppNumber() === $source->pivot->line_number);
    }

    public function settings()
    {
        return $this->hasMany(TeamSetting::class);
    }

    public function externalAccounts()
    {
        return $this->hasMany(ExternalAccount::class);
    }

    public function teamSocialConnections()
    {
        return $this->hasMany(TeamSocialConnection::class);
    }

    /**
     * Team-scoped files (documents, brand assets) stored in team_files with Spatie media.
     */
    public function teamFiles()
    {
        return $this->hasMany(TeamFile::class);
    }

    public function billingAffiliateCommissionsAsReferrer()
    {
        return $this->hasMany(BillingAffiliateCommission::class, 'referrer_team_id');
    }

    public function billingAffiliateCommissionsAsPayer()
    {
        return $this->hasMany(BillingAffiliateCommission::class, 'paying_team_id');
    }

    public function affiliateInvitations()
    {
        return $this->hasMany(AffiliateInvitation::class);
    }

    public function wasReferredByAnotherTeam(): bool
    {
        return trim((string) ($this->referred_by ?? '')) !== '';
    }

    public function canUseAffiliateProgram(): bool
    {
        return ! $this->wasReferredByAnotherTeam();
    }

    /**
     * Find a team by any of its Stripe customer IDs (main stripe_id or per-category settings).
     */
    public static function findByStripeCustomerId(string $stripeCustomerId): ?self
    {
        $team = static::where('stripe_id', $stripeCustomerId)->first();
        if ($team)
        {
            return $team;
        }

        $setting = TeamSetting::where('key', 'like', 'stripe_id_%')
            ->where('value', $stripeCustomerId)
            ->first();

        return $setting ? $setting->team : null;
    }

    /**
     * All mailboxes for the team (shared + personal). Prefer {@see teamMailboxes()} or scopes when listing UI.
     */
    public function mailboxes()
    {
        return $this->hasMany(Mailbox::class);
    }

    /**
     * Shared company mailboxes (not owned by a user).
     */
    public function teamMailboxes()
    {
        return $this->hasMany(Mailbox::class)->whereNull('user_id');
    }

    public function shopDefaultMarkupPercent(): float
    {
        $value = $this->getSetting('shop_default_markup_percent', 0);

        if (! is_numeric($value))
        {
            return 0.0;
        }

        return max(0.0, min(1000.0, (float) $value));
    }

    public function getSetting($key, $default = null)
    {
        // If settings are already loaded, use them to avoid N+1 queries
        if ($this->relationLoaded('settings'))
        {
            $setting = $this->settings->firstWhere('key', $key);

            return $setting ? $setting->value : $default;
        }

        // Otherwise, query the database
        return $this->settings()->where('key', $key)->first()?->value ?? $default;
    }

    public function getHostingContactEmail(): ?string
    {
        $config = $this->getSetting('business_config', []);

        if (is_string($config))
        {
            $config = json_decode($config, true) ?: [];
        }

        if (is_array($config))
        {
            foreach (['business_email', 'contact_email'] as $key)
            {
                $email = trim((string) ($config[$key] ?? ''));

                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))
                {
                    return $email;
                }
            }
        }

        $ownerEmail = trim((string) ($this->owner?->email ?? ''));

        return $ownerEmail !== '' && filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)
            ? $ownerEmail
            : null;
    }

    public function setSetting($key, $value, $options = [])
    {
        $defaultOptions = [
            'type' => 'string',
            'group' => 'general',
            'is_encrypted' => false,
        ];

        $options = array_merge($defaultOptions, $options);

        $setting = $this->settings()->firstOrNew(['key' => $key]);

        if (! $setting->exists)
        {
            $this->syncTeamSettingsSequenceIfNeeded();
        }

        $setting->fill([
            'type' => $options['type'],
            'group' => $options['group'],
            'is_encrypted' => $options['is_encrypted'],
        ]);

        $setting->value = $value;
        $saved = $setting->save();

        if ($this->relationLoaded('settings'))
        {
            $this->unsetRelation('settings');
        }

        return $saved;
    }

    public function removeSetting(string $key): void
    {
        $this->settings()->where('key', $key)->delete();

        if ($this->relationLoaded('settings'))
        {
            $this->setRelation(
                'settings',
                $this->settings->reject(fn ($setting) => $setting->key === $key)->values(),
            );
        }
    }

    /**
     * Team API tokens (multiple per team). Migrates legacy single-token settings when needed.
     *
     * @return array<int, array{id: string, name: string, hash: string, plain: ?string, abilities: string, created_at: ?string}>
     */
    public function getApiTokens(bool $persistMigration = true): array
    {
        $tokens = $this->normalizeApiTokensSetting($this->getSetting('api_tokens', []));

        $legacyHash = $this->getSetting('api_token_hash');
        if (! empty($legacyHash) && $tokens === [])
        {
            $tokens[] = [
                'id' => (string) Str::uuid(),
                'name' => (string) $this->getSetting('api_token_name', 'API Access Token'),
                'hash' => (string) $legacyHash,
                'plain' => $this->getSetting('api_token_plain'),
                'abilities' => (string) $this->getSetting('api_token_abilities', '*'),
                'created_at' => $this->getSetting('api_token_created_at') ?: now()->toDateTimeString(),
            ];

            if ($persistMigration)
            {
                $this->persistApiTokens($tokens);
                $this->clearLegacyApiTokenSettings();
            }
        }

        return array_values($tokens);
    }

    /**
     * @return array{id: string, name: string, hash: string, plain: ?string, abilities: string, created_at: ?string}|null
     */
    public function findApiTokenById(string $tokenId): ?array
    {
        foreach ($this->getApiTokens() as $token)
        {
            if (($token['id'] ?? null) === $tokenId)
            {
                return $token;
            }
        }

        return null;
    }

    /**
     * @return array{id: string, name: string, hash: string, plain: ?string, abilities: string, created_at: ?string}|null
     */
    public function findApiTokenByHash(string $tokenHash): ?array
    {
        foreach ($this->getApiTokens(persistMigration: false) as $token)
        {
            if (($token['hash'] ?? null) === $tokenHash)
            {
                return $token;
            }
        }

        $legacyHash = $this->getSetting('api_token_hash');
        if (! empty($legacyHash) && $legacyHash === $tokenHash)
        {
            return [
                'id' => 'legacy',
                'name' => (string) $this->getSetting('api_token_name', 'API Access Token'),
                'hash' => (string) $legacyHash,
                'plain' => $this->getSetting('api_token_plain'),
                'abilities' => (string) $this->getSetting('api_token_abilities', '*'),
                'created_at' => $this->getSetting('api_token_created_at'),
            ];
        }

        return null;
    }

    public static function findByPlainApiToken(?string $plain): ?self
    {
        $plain = trim((string) $plain);
        if ($plain === '')
        {
            return null;
        }

        $tokenHash = hash('sha256', $plain);

        return static::query()
            ->whereHas('settings', function ($query)
            {
                $query->whereIn('key', ['api_token_hash', 'api_tokens']);
            })
            ->with('settings')
            ->get()
            ->first(function (self $team) use ($tokenHash)
            {
                return $team->findApiTokenByHash($tokenHash) !== null;
            });
    }

    /**
     * @return array{token: array{id: string, name: string, hash: string, plain: string, abilities: string, created_at: string}, plain: string}
     */
    public function createApiToken(string $name, string $abilities = '*'): array
    {
        $plain = bin2hex(random_bytes(32));
        $token = [
            'id' => (string) Str::uuid(),
            'name' => $name,
            'hash' => hash('sha256', $plain),
            'plain' => $plain,
            'abilities' => $abilities,
            'created_at' => now()->toDateTimeString(),
        ];

        $tokens = $this->getApiTokens();
        $tokens[] = $token;
        $this->persistApiTokens($tokens);

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * Create or restore a named API token with a known plain value.
     *
     * @return array{id: string, name: string, hash: string, plain: string, abilities: string, created_at: string}
     */
    public function ensureApiToken(string $name, string $plain, string $abilities = '*'): array
    {
        $plain = trim($plain);
        $hash = hash('sha256', $plain);
        $tokens = $this->getApiTokens();

        foreach ($tokens as $index => $token)
        {
            if (($token['name'] ?? null) !== $name)
            {
                continue;
            }

            $tokens[$index]['hash'] = $hash;
            $tokens[$index]['plain'] = $plain;
            $tokens[$index]['abilities'] = $abilities;
            $this->persistApiTokens($tokens);

            return [
                'id' => (string) ($tokens[$index]['id'] ?? ''),
                'name' => $name,
                'hash' => $hash,
                'plain' => $plain,
                'abilities' => $abilities,
                'created_at' => (string) ($tokens[$index]['created_at'] ?? now()->toDateTimeString()),
            ];
        }

        $token = [
            'id' => (string) Str::uuid(),
            'name' => $name,
            'hash' => $hash,
            'plain' => $plain,
            'abilities' => $abilities,
            'created_at' => now()->toDateTimeString(),
        ];

        $tokens[] = $token;
        $this->persistApiTokens($tokens);

        return $token;
    }

    public function updateApiTokenMeta(string $tokenId, string $name, string $abilities): bool
    {
        $tokens = $this->getApiTokens();
        $updated = false;

        foreach ($tokens as $index => $token)
        {
            if (($token['id'] ?? null) !== $tokenId)
            {
                continue;
            }

            $tokens[$index]['name'] = $name;
            $tokens[$index]['abilities'] = $abilities;
            $updated = true;
            break;
        }

        if (! $updated)
        {
            return false;
        }

        $this->persistApiTokens($tokens);

        return true;
    }

    public function revokeApiTokenById(string $tokenId): bool
    {
        $tokens = $this->getApiTokens();
        $filtered = array_values(array_filter(
            $tokens,
            fn (array $token): bool => ($token['id'] ?? null) !== $tokenId,
        ));

        if (count($filtered) === count($tokens))
        {
            return false;
        }

        $this->persistApiTokens($filtered);

        return true;
    }

    /**
     * @param  array<int, array{id: string, name: string, hash: string, plain: ?string, abilities: string, created_at: ?string}>  $tokens
     */
    public function persistApiTokens(array $tokens): void
    {
        $this->setSetting('api_tokens', array_values($tokens), [
            'group' => 'api',
            'type' => 'json',
            'is_encrypted' => true,
        ]);

        $this->clearLegacyApiTokenSettings();

        if ($this->relationLoaded('settings'))
        {
            $this->unsetRelation('settings');
            $this->load('settings');
        }
    }

    public function clearLegacyApiTokenSettings(): void
    {
        foreach (['api_token_hash', 'api_token_plain', 'api_token_name', 'api_token_abilities', 'api_token_created_at'] as $key)
        {
            $this->removeSetting($key);
        }
    }

    /**
     * @return array<int, array{id: string, name: string, hash: string, plain: ?string, abilities: string, created_at: ?string}>
     */
    protected function normalizeApiTokensSetting(mixed $tokens): array
    {
        if (is_string($tokens))
        {
            $tokens = json_decode($tokens, true) ?: [];
        }

        if (! is_array($tokens))
        {
            return [];
        }

        return array_values(array_filter($tokens, function ($token): bool
        {
            return is_array($token) && ! empty($token['hash'] ?? null);
        }));
    }

    private function syncTeamSettingsSequenceIfNeeded(): void
    {
        if (DB::getDriverName() !== 'pgsql')
        {
            return;
        }

        DB::statement("
            SELECT setval(
                pg_get_serial_sequence('team_settings', 'id'),
                COALESCE((SELECT MAX(id) FROM team_settings), 0) + 1,
                false
            )
        ");
    }

    public function hasPasswordsMasterKey(): bool
    {
        return filled($this->getSetting('passwords_master_key_hash'));
    }

    public function verifyPasswordsMasterKey(string $plainMasterKey): bool
    {
        $hash = $this->getSetting('passwords_master_key_hash');
        if (! is_string($hash) || $hash === '')
        {
            return false;
        }

        return Hash::check($plainMasterKey, $hash);
    }

    /**
     * Get the contacts for this team.
     */
    public function contacts()
    {
        return $this->hasMany(Contact::class, 'team_id');
    }

    /**
     * Get the message deliveries for this team.
     */
    public function messageDeliveries()
    {
        return $this->hasManyThrough(
            \App\Models\MessageDelivery::class,
            \App\Models\Message::class,
            'team_id', // Foreign key on messages table
            'message_id', // Foreign key on message_deliveries table
            'id', // Local key on teams table
            'id', // Local key on messages table
        );
    }

    public function paymentAccounts()
    {
        return $this->hasMany(PaymentAccount::class);
    }

    /**
     * Get the modules enabled for this team.
     */
    public function modules()
    {
        return $this->belongsToMany(Module::class)
            ->withPivot('settings', 'status')
            ->withTimestamps();
    }

    /**
     * Check if a specific module is active for this team.
     */
    public function hasModule($moduleKey)
    {
        // Use eager loaded modules if available to avoid N+1 queries
        if ($this->relationLoaded('modules'))
        {
            return $this->modules
                ->where('key', $moduleKey)
                ->where('pivot.status', 1)
                ->isNotEmpty();
        }

        // Fallback to query if modules not loaded
        return $this->modules()
            ->where('key', $moduleKey)
            ->where('module_team.status', 1)
            ->exists();
    }

    /**
     * Enable a module for this team.
     */
    public function enableModule($moduleKey, $settings = null)
    {
        $module = Module::where('key', $moduleKey)->first();

        if (! $module)
        {
            return false;
        }

        $existingPivot = $this->modules()
            ->where('modules.id', $module->id)
            ->first();

        if ($existingPivot)
        {
            $this->modules()->updateExistingPivot($module->id, [
                'status' => 1,
                'settings' => $settings ? json_encode($settings) : $existingPivot->pivot->settings,
            ]);
        } else
        {
            $this->modules()->attach($module->id, [
                'status' => 1,
                'settings' => $settings ? json_encode($settings) : null,
            ]);
        }

        if ($moduleKey === 'performance_insights')
        {
            $this->load('modules');
            \App\Support\TeamDefaultShortcuts::applyPerformanceInsightsTeamDefaults($this);
        }

        return true;
    }

    /**
     * Disable a module for this team.
     */
    public function disableModule($moduleKey)
    {
        $module = Module::where('key', $moduleKey)->first();

        if (! $module)
        {
            return false;
        }

        $this->modules()->updateExistingPivot($module->id, [
            'status' => 0,
        ]);

        return true;
    }

    /**
     * Generate a secure hash for the team ID (same as TeamAssetRepository)
     */
    public function getTeamHash($teamId = null)
    {
        $teamId = $teamId ?? $this->id;

        return static::generateTeamHash($teamId);
    }

    /**
     * Generate a secure hash for any team ID (static version)
     */
    public static function generateTeamHash($teamId)
    {
        return substr(md5('team_salt_'.$teamId.'_'.config('app.key')), 0, 12);
    }

    public function haciendaShareHash(): string
    {
        $existing = $this->getSetting('hacienda_share_hash');

        if (is_string($existing) && $existing !== '')
        {
            return $existing;
        }

        $hash = Str::random(40);
        $this->setSetting('hacienda_share_hash', $hash, [
            'group' => 'finance',
        ]);

        return $hash;
    }

    public function haciendaShareUrl(int $year, string $period): string
    {
        return route('hacienda.public', [
            'hash' => $this->haciendaShareHash(),
            'vat_year' => $year,
            'vat_period' => $period,
        ]);
    }

    /**
     * Get Twilio configuration for this team.
     */
    public function getTwilioConfig()
    {
        return [
            'sid' => $this->getSetting('twilio_sid'),
            'token' => $this->getSetting('twilio_token'),
            'sms_from' => $this->getSetting('twilio_sms_from'),
            'whatsapp_from' => $this->getSetting('twilio_whatsapp_from'),
            'webhook_url' => $this->getTwilioWebhookUrl(),
            'status_callback_url' => $this->getTwilioStatusCallbackUrl(),
        ];
    }

    /**
     * Get the webhook URL for this team.
     */
    public function getTwilioWebhookUrl()
    {
        $customUrl = $this->getSetting('twilio_webhook_url');

        if (! empty($customUrl))
        {
            return $customUrl;
        }

        // Generate team-specific webhook URL using deterministic hash
        $hash = $this->getTeamHash();

        return url("/twilio/webhook/{$hash}");
    }

    /**
     * Get the status callback URL for this team.
     */
    public function getTwilioStatusCallbackUrl()
    {
        $customUrl = $this->getSetting('twilio_status_callback_url');

        if (! empty($customUrl))
        {
            return $customUrl;
        }

        // Generate team-specific status callback URL using deterministic hash
        $hash = $this->getTeamHash();

        return url("/twilio/status/{$hash}");
    }

    /**
     * Get the WhatsApp Assistant number for this team (driver-agnostic).
     * Uses whatsapp_from first, then falls back to twilio_whatsapp_from.
     */
    public function getWhatsAppFrom(): ?string
    {
        return $this->getSetting('whatsapp_from') ?: $this->getSetting('twilio_whatsapp_from');
    }

    /**
     * WhatsApp channel for this team. Unset teams default to Baileys (local).
     */
    public function getWhatsAppDriver(): string
    {
        $raw = $this->getSetting(WhatsAppDriver::SETTING_KEY);

        return WhatsAppDriver::normalize(is_string($raw) ? $raw : null);
    }

    public function usesLocalWhatsApp(): bool
    {
        return $this->getWhatsAppDriver() === WhatsAppDriver::LOCAL;
    }

    public function allowsClosedWhatsAppWindow(): bool
    {
        $raw = $this->getSetting(WhatsAppCustomerServiceWindow::SETTING_KEY, null);
        if ($raw === null || $raw === '')
        {
            return true;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDecodedBusinessConfig(): array
    {
        $saved = $this->getSetting('business_config', []);
        if (is_string($saved))
        {
            $saved = json_decode($saved, true) ?: [];
        }

        return is_array($saved) ? $saved : [];
    }

    public function isPublicCatalogEnabled(): bool
    {
        return filter_var($this->getSetting('public_catalog_enabled'), FILTER_VALIDATE_BOOLEAN);
    }

    public function googleContactsInboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('google_contacts_inbound_sync_enabled', false);
    }

    public function googleCalendarInboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('google_calendar_inbound_sync_enabled', false);
    }

    public function googleContactsOutboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('google_contacts_outbound_sync_enabled', false);
    }

    public function googleCalendarOutboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('google_calendar_outbound_sync_enabled', false);
    }

    public function webdavContactsInboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_contacts_inbound_sync_enabled', false);
    }

    public function webdavCalendarInboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_calendar_inbound_sync_enabled', false);
    }

    public function webdavTasksInboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_tasks_inbound_sync_enabled', false);
    }

    public function webdavContactsOutboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_contacts_outbound_sync_enabled', false);
    }

    public function webdavCalendarOutboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_calendar_outbound_sync_enabled', false);
    }

    public function webdavTasksOutboundSyncEnabled(): bool
    {
        return $this->booleanTeamSetting('webdav_tasks_outbound_sync_enabled', false);
    }

    private function booleanTeamSetting(string $key, bool $default): bool
    {
        $raw = $this->getSetting($key);

        if ($raw === null || $raw === '')
        {
            return $default;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether daily performance insights create an in-app notification (navbar bell).
     */
    public function performanceInsightsInAppNotificationEnabled(): bool
    {
        if (! $this->hasModule('performance_insights'))
        {
            return false;
        }

        return filter_var(
            $this->getSetting('performance_insights_in_app_notification', true),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * When the HTTP webhook has no resolved team ($team is null), infer receiving team from
     * {@see findByWhatsAppNumber} (team_settings: whatsapp_from / twilio_whatsapp_from).
     * Local Baileys webhooks normally send team_id so $team is set.
     *
     * @param  string  $cleanToDigits  Digits-only destination number from the webhook.
     */
    public static function resolveInboundWebhookTeamId(?int $routeTeamId, string $cleanToDigits): ?int
    {
        $cleanToDigits = preg_replace('/[^0-9]/', '', $cleanToDigits) ?? '';

        if ($cleanToDigits !== '' && strlen($cleanToDigits) >= 8 && Schema::hasTable('team_settings'))
        {
            $byNumber = static::findByWhatsAppNumber($cleanToDigits);
            if ($byNumber !== null)
            {
                return (int) $byNumber->id;
            }
        }

        if ($routeTeamId !== null && $routeTeamId > 0)
        {
            return $routeTeamId;
        }

        return null;
    }

    /**
     * Normalize wizard "business_website" (or route segment) to hostname only: lowercase, no scheme, path, or trailing slash.
     */
    public static function normalizePublicShopDomain(?string $website): ?string
    {
        if ($website === null)
        {
            return null;
        }

        $website = trim($website);
        if ($website === '')
        {
            return null;
        }

        $toParse = $website;
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $toParse))
        {
            $toParse = 'https://'.ltrim($toParse, '/');
        }

        $parts = parse_url($toParse);
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

        if ($host !== '')
        {
            return $host;
        }

        if (isset($parts['path']))
        {
            $segment = strtolower(trim((string) $parts['path'], '/'));
            $segment = explode('/', $segment)[0] ?? '';

            if ($segment !== '' && preg_match('/^[a-z0-9.-]+$/i', $segment) === 1)
            {
                return $segment;
            }
        }

        return null;
    }

    /**
     * Host used in /shop/{host} from business_config.business_website.
     */
    public function getPublicCatalogShopDomain(): ?string
    {
        $website = trim((string) ($this->getDecodedBusinessConfig()['business_website'] ?? ''));

        return static::normalizePublicShopDomain($website);
    }

    public function publicSiteUrl(): ?string
    {
        $website = trim((string) ($this->getDecodedBusinessConfig()['business_website'] ?? ''));
        if ($website === '')
        {
            return null;
        }

        if (! preg_match('#^https?://#i', $website))
        {
            $website = 'https://'.$website;
        }

        $parts = parse_url($website);
        if (! is_array($parts) || empty($parts['host']))
        {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true))
        {
            return null;
        }

        $origin = $scheme.'://'.strtolower((string) $parts['host']);
        if (! empty($parts['port']))
        {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /**
     * URL segment from business_config.business_name (fallback: team name) for the public store path.
     * Preferred over website host when building canonical catalog URLs.
     */
    public function getPublicCatalogNameSlug(): ?string
    {
        $config = $this->getDecodedBusinessConfig();
        $name = trim((string) ($config['business_name'] ?? ''));
        if ($name === '')
        {
            $name = trim((string) $this->name);
        }
        if ($name === '')
        {
            return null;
        }

        $slug = Str::slug($name);

        return $slug !== '' ? $slug : null;
    }

    public function publicShopAppUrl(): string
    {
        return rtrim((string) config('services.shop.url', 'https://shop.idoneo.dev'), '/');
    }

    /**
     * Prefer business_name (fallback: team name), then business website host.
     */
    public function publicCatalogPathSlug(): ?string
    {
        return $this->getPublicCatalogNameSlug() ?? $this->getPublicCatalogShopDomain();
    }

    public function publicCatalogShopUrl(): ?string
    {
        $slug = $this->publicCatalogPathSlug();
        if ($slug === null)
        {
            return null;
        }

        return $this->publicShopAppUrl().'/'.$slug;
    }

    public function publicCatalogProductUrl(?string $code): ?string
    {
        $slug = $this->publicCatalogPathSlug();
        if ($slug === null)
        {
            return null;
        }

        $code = trim((string) $code);
        if ($code === '')
        {
            return $this->publicCatalogShopUrl();
        }

        return $this->publicShopAppUrl().'/p/'.$slug.'/'.rawurlencode($code);
    }

    /**
     * Resolve team for public catalog: match business website host first, then slug of business/team name.
     * When multiple teams share the same name slug, returns null (ambiguous).
     */
    public static function findForPublicCatalog(string $slug): ?self
    {
        $enabledIds = [];
        foreach (TeamSetting::query()->where('key', 'public_catalog_enabled')->get(['team_id', 'value']) as $row)
        {
            if (filter_var($row->value, FILTER_VALIDATE_BOOLEAN))
            {
                $enabledIds[] = (int) $row->team_id;
            }
        }

        $enabledTeams = $enabledIds === []
            ? []
            : static::query()
                ->with(['settings' => function ($query): void
                {
                    $query->where('key', 'business_config');
                }])
                ->whereIn('id', $enabledIds)
                ->get()
                ->all();

        $requestedDomain = static::normalizePublicShopDomain($slug);
        if ($requestedDomain !== null && $requestedDomain !== '')
        {
            foreach ($enabledTeams as $team)
            {
                $domain = $team->getPublicCatalogShopDomain();
                if ($domain !== null && hash_equals($domain, $requestedDomain))
                {
                    return $team;
                }
            }
        }

        $requestedNameSlug = Str::slug($slug);
        if ($requestedNameSlug === '')
        {
            return null;
        }

        $nameMatches = [];
        foreach ($enabledTeams as $team)
        {
            $nameSlug = $team->getPublicCatalogNameSlug();
            if ($nameSlug !== null && hash_equals($nameSlug, $requestedNameSlug))
            {
                $nameMatches[] = $team;
            }
        }

        if (count($nameMatches) === 1)
        {
            return $nameMatches[0];
        }

        return null;
    }

    /**
     * Same slug matching as the public catalog, including teams that never enabled the Livewire shop.
     */
    public static function findByCatalogSlug(string $slug): ?self
    {
        $enabled = static::findForPublicCatalog($slug);
        if ($enabled)
        {
            return $enabled;
        }

        $requestedDomain = static::normalizePublicShopDomain($slug);
        $requestedNameSlug = Str::slug($slug);
        $domainMatches = [];
        $nameMatches = [];

        foreach (static::query()->with(['settings' => function ($query): void
        {
            $query->where('key', 'business_config');
        }])->get() as $team)
        {
            $domain = $team->getPublicCatalogShopDomain();
            if ($requestedDomain !== null && $requestedDomain !== '' && $domain !== null && hash_equals($domain, $requestedDomain))
            {
                $domainMatches[] = $team;
            }

            $nameSlug = $team->getPublicCatalogNameSlug();
            if ($requestedNameSlug !== '' && $nameSlug !== null && hash_equals($nameSlug, $requestedNameSlug))
            {
                $nameMatches[] = $team;
            }
        }

        if (count($domainMatches) === 1)
        {
            return $domainMatches[0];
        }

        if (count($nameMatches) === 1)
        {
            return $nameMatches[0];
        }

        return null;
    }

    /**
     * Digits-only WhatsApp for checkout links.
     */
    public function catalogCheckoutWhatsAppDigits(): ?string
    {
        $raw = $this->getWhatsAppFrom();
        if ($raw === null || $raw === '')
        {
            return null;
        }

        $digits = preg_replace('/\D/', '', (string) $raw);

        return $digits !== '' ? $digits : null;
    }

    /**
     * Base URL of the Node WhatsApp service for this team (one instance per team = one number per team, no disconnects).
     * If set (whatsapp_service_url), use it; otherwise use the global config.
     */
    public function getWhatsAppServiceBaseUrl(): string
    {
        $url = $this->getSetting('whatsapp_service_url');
        if ($url !== null && $url !== '')
        {
            return rtrim((string) $url, '/');
        }

        return rtrim(config('whatsapp.local.base_url', ''), '/');
    }

    /**
     * Ensure this WhatsApp number is only linked to the given team.
     * Removes whatsapp_from/twilio_whatsapp_from with this value from any other team.
     */
    public static function ensureOnlyTeamHasWhatsAppNumber(int $teamId, string $normalizedNumber): void
    {
        $normalizedNumber = preg_replace('/[^0-9]/', '', $normalizedNumber);
        if ($normalizedNumber === '')
        {
            return;
        }

        TeamSetting::whereIn('key', ['whatsapp_from', 'twilio_whatsapp_from'])
            ->where('value', $normalizedNumber)
            ->where('team_id', '!=', $teamId)
            ->delete();
    }

    /**
     * Find a team by its WhatsApp Assistant number (normalized digits only).
     */
    public static function findByWhatsAppNumber(string $normalizedNumber): ?self
    {
        $normalizedNumber = preg_replace('/[^0-9]/', '', $normalizedNumber);
        if ($normalizedNumber === '')
        {
            return null;
        }

        $settings = TeamSetting::whereIn('key', ['whatsapp_from', 'twilio_whatsapp_from'])
            ->whereNotNull('value')
            ->get();

        foreach ($settings as $setting)
        {
            $value = $setting->value;
            if (is_string($value) && preg_replace('/[^0-9]/', '', $value) === $normalizedNumber)
            {
                return $setting->team;
            }
        }

        return null;
    }

    /** Token expiry minutes for WhatsApp link. */
    public static function whatsAppLinkTokenExpiryMinutes(): int
    {
        return 15;
    }

    /**
     * Generate a signed token for linking a WhatsApp number to this team (expires in 15 minutes).
     */
    public function generateWhatsAppLinkToken(): string
    {
        return encrypt([
            'team_id' => $this->id,
            'exp' => now()->addMinutes(static::whatsAppLinkTokenExpiryMinutes())->timestamp,
        ]);
    }

    /**
     * Parse and validate a WhatsApp link token; returns the team or null if invalid/expired.
     */
    public static function fromWhatsAppLinkToken(string $token): ?self
    {
        try
        {
            $payload = decrypt($token);
            if (! is_array($payload) || empty($payload['team_id']) || empty($payload['exp']))
            {
                return null;
            }
            if ((int) $payload['exp'] < time())
            {
                return null;
            }

            return static::find($payload['team_id']);
        } catch (\Throwable)
        {
            return null;
        }
    }

    /**
     * Find a team by webhook hash.
     */
    public static function findByWebhookHash($hash)
    {
        // Since the hash is deterministic, we need to check all teams
        // In practice, this is efficient because most apps don't have thousands of teams
        return static::get()->first(function ($team) use ($hash)
        {
            return static::generateTeamHash($team->id) === $hash;
        });
    }

    /**
     * Check if Twilio is configured for this team.
     */
    public function hasTwilioConfig()
    {
        return ! empty($this->getSetting('twilio_sid')) && ! empty($this->getSetting('twilio_token'));
    }

    public function hasStripeConfig(): bool
    {
        return ! empty($this->getSetting('stripe_public')) && ! empty($this->getSetting('stripe_secret'));
    }

    /**
     * Team-wide sender (notifications, affiliates, system emails for this team).
     *
     * @return array{from_name: string, from_address: string}
     */
    public function getTeamEmailSender(): array
    {
        return [
            'from_name' => trim((string) $this->getSetting('mail_from_name')),
            'from_address' => trim((string) $this->getSetting('mail_from_address')),
        ];
    }

    public function hasTeamEmailSenderConfigured(): bool
    {
        $sender = $this->getTeamEmailSender();

        return $sender['from_name'] !== '' && $sender['from_address'] !== '';
    }

    /**
     * Sender used by transactional communications. Team sender wins; Mailer sender is the fallback.
     *
     * @return array{from_name: string, from_address: string}
     */
    public function getCommunicationEmailSender(): array
    {
        $sender = $this->getTeamEmailSender();
        if ($sender['from_address'] === '')
        {
            return $this->getMailerEmailSender();
        }

        return $sender;
    }

    /**
     * Mailer campaign sender. Uses mailer override when complete, otherwise team sender.
     *
     * @return array{from_name: string, from_address: string}
     */
    public function getMailerEmailSender(): array
    {
        $mailerName = trim((string) $this->getSetting('mailer_from_name'));
        $mailerAddress = trim((string) $this->getSetting('mailer_from_address'));

        if ($mailerName !== '' && $mailerAddress !== '')
        {
            return [
                'from_name' => $mailerName,
                'from_address' => $mailerAddress,
            ];
        }

        return $this->getTeamEmailSender();
    }

    public function hasMailerSenderOverrideConfigured(): bool
    {
        $mailerName = trim((string) $this->getSetting('mailer_from_name'));
        $mailerAddress = trim((string) $this->getSetting('mailer_from_address'));

        return $mailerName !== '' && $mailerAddress !== '';
    }

    /**
     * Get outgoing email configuration for this team (SMTP from team settings with .env fallback).
     */
    public function getOutgoingEmailConfig()
    {
        $sender = $this->getMailerEmailSender();

        return [
            'host' => $this->getSetting('mail_host', env('MAIL_HOST')),
            'port' => $this->getSetting('mail_port', env('MAIL_PORT')),
            'username' => $this->getSetting('mail_username', env('MAIL_USERNAME')),
            'password' => $this->getSetting('mail_password', env('MAIL_PASSWORD')),
            'encryption' => $this->getSetting('mail_encryption', env('MAIL_ENCRYPTION')),
            'from_address' => $sender['from_address'],
            'from_name' => $sender['from_name'],
        ];
    }

    /**
     * Get incoming email configuration for this team.
     */
    public function getIncomingEmailConfig()
    {
        return [
            'host' => $this->getSetting('imap_host'),
            'port' => $this->getSetting('imap_port', '993'),
            'username' => $this->getSetting('imap_username'),
            'password' => $this->getSetting('imap_password'),
            'encryption' => $this->getSetting('imap_encryption', 'ssl'),
        ];
    }

    /**
     * Whether Mailer campaigns can be sent (team sender or mailer override complete).
     */
    public function hasOutgoingEmailSenderConfigured(): bool
    {
        $sender = $this->getMailerEmailSender();

        return $sender['from_name'] !== '' && $sender['from_address'] !== '';
    }

    /**
     * Check if outgoing email is configured for this team.
     */
    public function hasOutgoingEmailConfig()
    {
        // Check only team settings, not fallbacks to env
        $host = $this->getSetting('mail_host');
        $username = $this->getSetting('mail_username');

        return ! empty($host) && ! empty($username);
    }

    /**
     * Check if this team is using the system's SMTP (should show advertising).
     */
    public function isUsingSystemSmtp()
    {
        return ! $this->hasOutgoingEmailConfig();
    }

    /**
     * Get the advertising footer HTML for teams using system SMTP.
     */
    public function getAdvertisingFooter()
    {
        if (! config('emailer.show_advertising_footer', false))
        {
            return '';
        }

        if (! $this->isUsingSystemSmtp())
        {
            return '';
        }

        $customFooter = trim((string) config('emailer.advertising_footer', ''));
        if ($customFooter !== '')
        {
            return $customFooter;
        }

        return '
		<div style="margin-top: 30px; padding: 20px; background-color: #f8f9fa; border-top: 1px solid #e9ecef; text-align: center; font-family: Arial, sans-serif;">
			<p style="margin: 0; color: #6c757d; font-size: 12px;">
				Este email fue enviado con
				<a href="https://revisionalpha.com/emailer" style="color: #007bff; text-decoration: none; font-weight: bold;">REVISION ALPHA Mailer</a>
			</p>
			<p style="margin: 5px 0 0 0; color: #6c757d; font-size: 11px;">
				Email Marketing fácil, rápido y seguro -
				<a href="https://revisionalpha.com/emailer" style="color: #007bff; text-decoration: none;">¡Empieza ahora!</a>
			</p>
		</div>';
    }

    /**
     * Check if incoming email is configured for this team.
     */
    public function hasIncomingEmailConfig()
    {
        return ! empty($this->getSetting('imap_host')) && ! empty($this->getSetting('imap_username'));
    }

    /**
     * Whether the team has saved a minimal business profile (wizard at team business config).
     */
    public function hasCompletedBusinessConfiguration(): bool
    {
        $config = $this->getSetting('business_config', []);
        if (! is_array($config))
        {
            return false;
        }

        return trim((string) ($config['business_name'] ?? '')) !== '';
    }

    /**
     * Stripe price IDs linked to the configured registration product (recurring checkout).
     *
     * @return Collection<int, string>
     */
    public static function registrationCheckoutStripePriceIds(): Collection
    {
        $productId = trim((string) config('registration.stripe_product_id', ''));

        if ($productId === '')
        {
            return collect();
        }

        return SubscriptionProduct::query()
            ->where(function ($query) use ($productId): void
            {
                $query->where('stripe_product', $productId)
                    ->orWhere('stripe_id', $productId);
            })
            ->pluck('stripe_price')
            ->filter(fn ($priceId): bool => is_string($priceId) && str_starts_with($priceId, 'price_'))
            ->unique()
            ->values();
    }

    /**
     * Whether the current team satisfies registration billing (active subscription for the registration product prices).
     */
    public function passesRegistrationBillingGate(): bool
    {
        $demoTeamIds = config('registration.demo_team_ids', []);

        if ($demoTeamIds !== [] && in_array((int) $this->id, $demoTeamIds, true))
        {
            return true;
        }

        $priceIds = static::registrationCheckoutStripePriceIds();

        foreach ($this->subscriptions()->get() as $subscription)
        {
            if (! $subscription->active())
            {
                continue;
            }

            if ($priceIds->isNotEmpty() && $priceIds->contains($subscription->stripe_price))
            {
                return true;
            }

            $data = $this->subscriptionGateMetadataAsArray($subscription->data);

            if (($data['registration_checkout'] ?? null) === '1' || ($data['registration_checkout'] ?? null) === 1)
            {
                return true;
            }

            if (($data['payment_link_signup'] ?? null) === '1' || ($data['payment_link_signup'] ?? null) === 1)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionGateMetadataAsArray(mixed $data): array
    {
        if (is_array($data))
        {
            return $data;
        }

        if (is_string($data) && $data !== '')
        {
            $decoded = json_decode($data, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    // Backwards compatibility methods (deprecated)

    /**
     * @deprecated Use getOutgoingEmailConfig() instead
     */
    public function getEmailConfig()
    {
        return $this->getOutgoingEmailConfig();
    }

    /**
     * @deprecated Use getIncomingEmailConfig() instead
     */
    public function getImapConfig()
    {
        return $this->getIncomingEmailConfig();
    }

    /**
     * @deprecated Use hasOutgoingEmailConfig() instead
     */
    public function hasEmailConfig()
    {
        return $this->hasOutgoingEmailConfig();
    }

    /**
     * @deprecated Use hasIncomingEmailConfig() instead
     */
    public function hasImapConfig()
    {
        return $this->hasIncomingEmailConfig();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function users()
    {
        return $this->belongsToMany(Jetstream::userModel(), Jetstream::membershipModel())
            ->withPivot(['role'])
            ->withTimestamps()
            ->as('membership');
    }
}
