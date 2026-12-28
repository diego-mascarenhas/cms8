<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    use HasFactory;
    use SoftDeletes;

    public $timestamps = true;

    protected $table = 'messages';

    /**
     * Message ids that share this From, cached for the gap queries.
     *
     * @var list<int>|null
     */
    private ?array $sameSenderMessageIdCache = null;

    public const PAUSE_REASON_SPAM = 'Se pausó porque el proveedor marcó el mensaje como spam.';

    private const PROVIDER_SPAM_MARKERS = ['rspam', 'classified as spam'];

    public const PAUSE_REASON_ERRORS = 'Se pausó por errores seguidos al enviar.';

    public const PAUSE_REASON_MANUAL = 'La pausaste manualmente.';

    protected $fillable = ['name', 'type_id', 'category_id', 'contact_status_id', 'contact_country_id', 'template_id', 'text', 'from_name', 'from_address', 'mail_html', 'metadata', 'status_id', 'pause_reason', 'show_unsubscribe', 'enable_open_tracking', 'enable_click_tracking', 'min_hours_between_emails', 'urgent', 'send_allowed_weekdays', 'send_window_start', 'send_window_end', 'team_id', 'started_at', 'scheduled_send_at'];

    protected $casts = [
        'metadata' => 'array',
        'status_id' => 'boolean',
        'show_unsubscribe' => 'boolean',
        'enable_open_tracking' => 'boolean',
        'enable_click_tracking' => 'boolean',
        'min_hours_between_emails' => 'integer',
        'urgent' => 'boolean',
        'send_allowed_weekdays' => 'array',
        'started_at' => 'datetime',
        'scheduled_send_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check())
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });

        static::creating(function ($model)
        {
            if (! $model->team_id && auth()->check())
            {
                $model->team_id = auth()->user()->currentTeam->id;
            }
        });
    }

    public function team()
    {
        return $this->belongsTo(\App\Models\Team::class);
    }

    /**
     * From used when this campaign sends.
     * Message override when the team may set one, otherwise the mailer default, otherwise the team sender.
     *
     * @return array{from_name: string, from_address: string}
     */
    public function resolvedMailerSender(Team $team): array
    {
        $name = trim((string) $this->from_name);
        $address = trim((string) $this->from_address);

        if ($name !== '' && $address !== '' && $team->allowsCustomMessageSender())
        {
            return [
                'from_name' => $name,
                'from_address' => $address,
            ];
        }

        return $team->getMailerEmailSender();
    }

    public function mailerFromAddress(): string
    {
        $this->loadMissing('team');
        if (! $this->team)
        {
            return mb_strtolower(trim((string) $this->from_address));
        }

        return mb_strtolower(trim($this->resolvedMailerSender($this->team)['from_address']));
    }

    public function gapRespectsSender(): bool
    {
        $this->loadMissing('team');

        return $this->team?->mailerGapRespectsSender() ?? true;
    }

    /**
     * Ids of this team's messages that send as the same From. Null keeps the wait across every sender.
     *
     * @return list<int>|null
     */
    public function sameSenderMessageIds(): ?array
    {
        if (! $this->gapRespectsSender())
        {
            return null;
        }

        if ($this->sameSenderMessageIdCache !== null)
        {
            return $this->sameSenderMessageIdCache;
        }

        $this->loadMissing('team');
        $team = $this->team;
        $team?->loadMissing('settings');
        $address = $this->mailerFromAddress();

        $ids = self::withoutGlobalScopes()
            ->where('team_id', $this->team_id)
            ->get(['id', 'from_name', 'from_address', 'team_id'])
            ->filter(function (Message $message) use ($team, $address): bool
            {
                if ($team)
                {
                    $message->setRelation('team', $team);
                }

                return $message->mailerFromAddress() === $address;
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        if (! in_array((int) $this->id, $ids, true))
        {
            $ids[] = (int) $this->id;
        }

        $this->sameSenderMessageIdCache = $ids;

        return $ids;
    }

    public function type()
    {
        return $this->belongsTo(MessageType::class);
    }

    public function category()
    {
        return $this->belongsTo(\App\Models\Category::class);
    }

    /**
     * Contact categories that define who receives this message (pivot message_categories).
     */
    public function contactCategories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'message_categories');
    }

    public function hasContactCategoryFilter(): bool
    {
        if ($this->relationLoaded('contactCategories'))
        {
            return $this->contactCategories->isNotEmpty();
        }

        return $this->contactCategories()->exists();
    }

    /**
     * @param  iterable<int|string|null>  $ids
     */
    public function syncMessageCategories(iterable $ids): void
    {
        $this->contactCategories()->sync(Category::onlyExistingIds($ids));
    }

    public function contactCategoriesLabel(): string
    {
        if (! $this->hasContactCategoryFilter())
        {
            return (string) __('app.message_form_categories_all');
        }

        $this->loadMissing('contactCategories');

        return $this->contactCategories->pluck('name')->implode(', ');
    }

    public function template()
    {
        return $this->belongsTo(\App\Models\Template::class);
    }

    public function deliveries()
    {
        return $this->hasMany(MessageDelivery::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MessageVersion::class)->orderByDesc('version');
    }

    public function campaigns(): BelongsToMany
    {
        return $this->belongsToMany(Campaign::class, 'campaign_message')
            ->withTimestamps();
    }

    public function contactStatus()
    {
        return $this->belongsTo(\App\Models\ContactStatus::class);
    }

    public function contactCountry(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Country::class, 'contact_country_id');
    }

    public function resolveMailHtml(): string
    {
        if (is_string($this->mail_html) && trim($this->mail_html) !== '')
        {
            return $this->mail_html;
        }

        if ($this->relationLoaded('template') || $this->template_id)
        {
            $template = $this->template;
            if ($template && is_array($template->gjs_data) && isset($template->gjs_data['html']))
            {
                return (string) $template->gjs_data['html'];
            }
        }

        return '';
    }

    public function resolveMailCss(): string
    {
        $template = $this->template;
        if ($template && is_array($template->gjs_data) && isset($template->gjs_data['css']))
        {
            return (string) $template->gjs_data['css'];
        }

        return '';
    }

    /**
     * @return list<string>
     */
    public static function demoEmailDomainsExcludedFromAudience(): array
    {
        return [
            '@example.org',
            '@example.net',
            '@example.com',
            '@demo.com',
            '@test.com',
            '@localhost',
            '@testing.com',
            '@dummy.com',
            '@fake.com',
        ];
    }

    /**
     * Contacts eligible for deliveries: optional contact categories (pivot), optional contact status, optional contact country, valid email, no demo domains.
     * When no categories are linked, all team contacts with email are included.
     * When contact_status_id is null, all statuses in the audience are included.
     * When contact_country_id is null, all countries in the audience are included.
     *
     * @return Builder<\App\Models\Contact>
     */
    public function audienceContactsQuery(): Builder
    {
        $query = Contact::query()
            ->where('team_id', $this->team_id)
            ->withMailableEmail();

        if ($this->hasContactCategoryFilter())
        {
            $categoryIds = $this->relationLoaded('contactCategories')
                ? $this->contactCategories->pluck('id')->all()
                : $this->contactCategories()->pluck('categories.id')->all();

            if ($categoryIds === [])
            {
                $query->whereRaw('1 = 0');
            } else
            {
                $query->whereHas('categories', function (Builder $categoryQuery) use ($categoryIds): void
                {
                    $categoryQuery->whereIn('categories.id', $categoryIds);
                });
            }
        }

        if ($this->contact_status_id)
        {
            $query->where('status_id', $this->contact_status_id);
        }

        if ($this->contact_country_id)
        {
            $query->where('country', $this->contact_country_id);
        }

        foreach (self::demoEmailDomainsExcludedFromAudience() as $domain)
        {
            $query->where('email', 'not like', '%'.$domain);
        }

        $query->where(function (Builder $channel): void
        {
            $channel->whereNull('data->channels->email->valid')
                ->orWhere('data->channels->email->valid', true);
        });

        return $query;
    }

    /**
     * Confirmed recipients first, then unconfirmed contacts. Within each group,
     * prefer clean histories. A send attempt alone does not confirm receipt.
     *
     * @param  array<int>  $contactIds
     * @return array<int, int> Priority by contact ID, lowest first.
     */
    public function deliveryPriorities(array $contactIds): array
    {
        if ($contactIds === [])
        {
            return [];
        }

        $priorities = array_fill_keys($contactIds, 2);
        $providerBlocks = [];
        $bindings = [];
        foreach (self::PROVIDER_SPAM_MARKERS as $marker)
        {
            $providerBlocks[] = 'LOWER(error_message) LIKE ? OR LOWER(bounce_reason) LIKE ?';
            array_push($bindings, '%'.$marker.'%', '%'.$marker.'%');
        }

        $history = MessageDelivery::query()
            ->where('team_id', $this->team_id)
            ->where('message_id', '!=', $this->id)
            ->whereIn('contact_id', $contactIds)
            ->groupBy('contact_id')
            ->select('contact_id')
            ->selectRaw('MAX(CASE WHEN opened_at IS NOT NULL OR clicked_at IS NOT NULL
                OR (delivered_at IS NOT NULL AND status_id <> 4 AND bounced_at IS NULL AND NULLIF(error_type, ?) IS NULL)
                THEN 1 ELSE 0 END) AS received', [''])
            ->selectRaw('MAX(CASE WHEN '.implode(' OR ', $providerBlocks).' THEN 0
                WHEN status_id = 4 OR bounced_at IS NOT NULL OR NULLIF(error_type, ?) IS NOT NULL
                THEN 1 ELSE 0 END) AS had_error', [...$bindings, ''])
            ->get();

        foreach ($history as $row)
        {
            $priorities[$row->contact_id] = ($row->received ? 0 : 2) + (int) $row->had_error;
        }

        return $priorities;
    }

    /**
     * Active client services first, then contacts who already had a service.
     *
     * @param  array<int>  $contactIds
     * @return array<int, int> Rank by contact ID, lowest first.
     */
    public function deliveryServiceRanks(array $contactIds): array
    {
        if ($contactIds === [])
        {
            return [];
        }

        $ranks = array_fill_keys($contactIds, 2);
        $formerIds = $this->contactIdsWithClientServices($contactIds, false);
        foreach ($formerIds as $contactId)
        {
            $ranks[$contactId] = 1;
        }

        foreach ($this->contactIdsWithClientServices($contactIds, true) as $contactId)
        {
            $ranks[$contactId] = 0;
        }

        return $ranks;
    }

    /**
     * @param  array<int>  $contactIds
     * @return list<int>
     */
    private function contactIdsWithClientServices(array $contactIds, bool $activeOnly): array
    {
        $serviceFilter = function ($service) use ($activeOnly): void
        {
            $service->withoutGlobalScopes()
                ->where('operation', 'sell');
            if ($activeOnly)
            {
                $service->where('status', '>=', 4);
            } else
            {
                $service->withTrashed();
            }
        };

        $linked = Contact::query()
            ->where('team_id', $this->team_id)
            ->whereIn('id', $contactIds)
            ->where(function (Builder $query) use ($serviceFilter): void
            {
                $query->whereHas('enterprises', function (Builder $enterprise) use ($serviceFilter): void
                {
                    $enterprise->where('team_id', $this->team_id)
                        ->whereHas('services', $serviceFilter);
                })->orWhereHas('currentEnterprise', function (Builder $enterprise) use ($serviceFilter): void
                {
                    $enterprise->where('team_id', $this->team_id)
                        ->whereHas('services', $serviceFilter);
                });
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values($linked);
    }

    /**
     * Pace of the last sends, while the campaign is actually sending.
     */
    public function currentSendPaceText(): ?string
    {
        if (! $this->status_id)
        {
            return null;
        }

        $this->loadMissing('team');

        $pendingAt = MessageDelivery::query()
            ->where('message_id', $this->id)
            ->whereNull('sent_at')
            ->where('status_id', 1)
            ->whereNotNull('scheduled_for')
            ->orderBy('scheduled_for')
            ->limit(50)
            ->get(['scheduled_for'])
            ->pluck('scheduled_for');

        if ($pendingAt->count() >= 2 && $pendingAt->first()->lte(now()->addMinutes(15)))
        {
            $horizon = $pendingAt->first()->copy()->addHours(6);
            $live = $pendingAt->filter(fn (Carbon $at): bool => $at->lte($horizon))->values();
            if ($live->count() >= 2)
            {
                $span = abs($live->first()->diffInSeconds($live->last()));
                $this->loadMissing('team');

                return $this->team?->mailerPaceTextForSpacing($span / ($live->count() - 1)) ?? 'Inmediata';
            }
        }

        if ($pendingAt->isNotEmpty() && $pendingAt->first()->gt(now()->addMinutes(15)))
        {
            return '0 envíos por hora';
        }

        $sentAt = MessageDelivery::query()
            ->where('message_id', $this->id)
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', now()->subMinutes(2))
            ->orderByDesc('sent_at')
            ->limit(2)
            ->get(['sent_at'])
            ->pluck('sent_at');

        if ($sentAt->count() < 2)
        {
            return null;
        }

        $seconds = (int) round(abs($sentAt[0]->diffInSeconds($sentAt[1])));
        $this->loadMissing('team');

        return $this->team?->mailerPaceTextForSpacing($seconds) ?? 'Inmediata';
    }

    /**
     * Rebuild pending send times from now, using the current pace.
     */
    public function reschedulePendingDeliveries(): void
    {
        $this->reflowPendingSendTimes(true);
    }

    /**
     * Place the next slice of a forced reschedule. Null means the pending queue is done.
     * The same origin keeps later slices on the clock started by the first slice.
     *
     * @return array{ready: int, waiting: int}|null
     */
    public function reschedulePendingSlice(int $readySkip, int $waitingSkip, int $limit, Carbon $origin): ?array
    {
        $groups = $this->pendingScheduleGroups();
        if ($groups === null)
        {
            return null;
        }

        $remaining = max(1, $limit);
        $readyNext = $this->placeScheduleGroup(
            $groups['ready'],
            $origin,
            true,
            $groups['fast'],
            true,
            $groups['spacingSeconds'],
            $groups['spacingCap'],
            $groups['slowSteps'],
            $readySkip,
            $remaining,
        );
        if ($readyNext !== null)
        {
            return [
                'ready' => $readyNext,
                'waiting' => $waitingSkip,
            ];
        }

        $waitingNext = $this->placeScheduleGroup(
            $groups['waiting'],
            $origin,
            true,
            $groups['fast'],
            false,
            $groups['spacingSeconds'],
            $groups['spacingCap'],
            $groups['slowSteps'],
            $waitingSkip,
            $remaining,
        );
        if ($waitingNext !== null)
        {
            return [
                'ready' => count($groups['ready']),
                'waiting' => $waitingNext,
            ];
        }

        return null;
    }

    /**
     * Ready contacts keep the live drip. A contact still inside the hours-between-news
     * wait is scheduled on their own clock and does not push the live drip forward.
     */
    public function reflowPendingSendTimes(bool $force = false): void
    {
        $origin = $force ? now() : $this->pendingScheduleOrigin();
        $groups = $this->pendingScheduleGroups();
        if ($groups === null)
        {
            return;
        }

        $remaining = null;
        $this->placeScheduleGroup(
            $groups['ready'],
            $origin,
            $force,
            $groups['fast'],
            true,
            $groups['spacingSeconds'],
            $groups['spacingCap'],
            $groups['slowSteps'],
            0,
            $remaining,
        );
        $this->placeScheduleGroup(
            $groups['waiting'],
            $origin,
            $force,
            $groups['fast'],
            false,
            $groups['spacingSeconds'],
            $groups['spacingCap'],
            $groups['slowSteps'],
            0,
            $remaining,
        );
    }

    /**
     * @return array{ready: list<array{delivery: MessageDelivery, not_before: Carbon, priority: int}>, waiting: list<array{delivery: MessageDelivery, not_before: Carbon, priority: int}>, fast: bool, spacingSeconds: float, spacingCap: int, slowSteps: bool}|null
     */
    private function pendingScheduleGroups(): ?array
    {
        $this->loadMissing('team');
        $pending = MessageDelivery::query()
            ->where('message_id', $this->id)
            ->whereNull('campaign_id')
            ->whereNull('sent_at')
            ->where('status_id', 1)
            ->with(['contact.country'])
            ->get();

        if ($pending->isEmpty())
        {
            return null;
        }

        $team = $this->team;
        $fast = (bool) $team?->sendsMailerWithoutSpacing();
        $spacingSeconds = $team?->mailerSendSpacingSeconds() ?? (86400 / 3000);
        $rawSpacing = max(1, (int) round($spacingSeconds));
        $spacingCap = $team?->mailerMaxAverageSpacingSeconds() ?? 300;
        $slowSteps = ! $fast && $rawSpacing >= $spacingCap;
        $contactIds = $pending->pluck('contact_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $priorities = $this->deliveryPriorities($contactIds);
        $serviceRanks = $this->deliveryServiceRanks($contactIds);
        $available = $this->nextAvailableByContactId($contactIds);

        $ready = [];
        $waiting = [];
        foreach ($pending as $delivery)
        {
            $contactId = (int) $delivery->contact_id;
            $notBefore = $delivery->contact
                ? ($available[$contactId] ?? now())->copy()
                : now();
            $item = [
                'delivery' => $delivery,
                'not_before' => $notBefore,
                'priority' => $priorities[$contactId] ?? 2,
            ];
            if ($notBefore->lte(now()))
            {
                $ready[] = $item;
            } else
            {
                $waiting[] = $item;
            }
        }

        $byPriority = static function (array $left, array $right) use ($priorities, $serviceRanks): int
        {
            $leftId = (int) $left['delivery']->contact_id;
            $rightId = (int) $right['delivery']->contact_id;
            $rank = ($serviceRanks[$leftId] ?? 2) <=> ($serviceRanks[$rightId] ?? 2);
            if ($rank !== 0)
            {
                return $rank;
            }

            $rank = ($priorities[$leftId] ?? 2) <=> ($priorities[$rightId] ?? 2);

            return $rank ?: $left['delivery']->id <=> $right['delivery']->id;
        };
        usort($ready, $byPriority);
        usort($waiting, function (array $left, array $right) use ($byPriority): int
        {
            $byTime = $left['not_before']->getTimestamp() <=> $right['not_before']->getTimestamp();
            if ($byTime !== 0)
            {
                return $byTime;
            }

            return $byPriority($left, $right);
        });

        return [
            'ready' => $ready,
            'waiting' => $waiting,
            'fast' => $fast,
            'spacingSeconds' => $spacingSeconds,
            'spacingCap' => $spacingCap,
            'slowSteps' => $slowSteps,
        ];
    }

    private function pendingScheduleOrigin(): Carbon
    {
        $lastSentAt = MessageDelivery::query()
            ->where('message_id', $this->id)
            ->whereNull('campaign_id')
            ->whereNotNull('sent_at')
            ->max('sent_at');

        if ($lastSentAt !== null)
        {
            return now();
        }

        return ($this->started_at ?? now())->copy();
    }

    /**
     * @param  list<array{delivery: MessageDelivery, not_before: Carbon, priority?: int}>  $group
     */
    private function placeScheduleGroup(
        array $group,
        Carbon $origin,
        bool $force,
        bool $fast,
        bool $readyGroup,
        float $spacingSeconds,
        int $spacingCap,
        bool $slowSteps,
        int $skip = 0,
        ?int &$remaining = null,
    ): ?int {
        $team = $this->team;
        $cursor = $origin->copy();

        foreach ($group as $index => $item)
        {
            if ($index < $skip)
            {
                if ($item['delivery']->scheduled_for !== null)
                {
                    $cursor = $item['delivery']->scheduled_for->copy();
                }

                continue;
            }

            if ($remaining !== null && $remaining <= 0)
            {
                return $index;
            }

            if ($fast)
            {
                $gap = $team?->mailerFastGapSeconds($index, (int) ($item['priority'] ?? 2)) ?? 60;
                $cursor = $cursor->copy()->addSeconds($gap);
                $ideal = $cursor->copy();
            } elseif ($slowSteps)
            {
                if ($index > 0)
                {
                    $cursor = $cursor->copy()->addSeconds($spacingCap);
                }
                $ideal = $cursor->copy();
            } else
            {
                $ideal = $origin->copy()->addSeconds((int) round($index * $spacingSeconds));
                $cursor = $ideal->copy();
            }

            if (! $readyGroup && $item['not_before']->gt($ideal))
            {
                $ideal = $item['not_before']->copy();
                $cursor = $ideal->copy();
            }

            $contact = $item['delivery']->contact;
            $aligned = $this->alignScheduledTimeWithSendingSchedule($ideal, $contact);
            $current = $item['delivery']->scheduled_for;
            $tooLate = $aligned->copy()->addHours(2);
            $outsideSchedule = $current !== null && ! $this->scheduledMomentIsAllowed($current, $contact);
            $replace = $force
                || $current === null
                || $outsideSchedule
                || ($readyGroup && $current->gt($tooLate))
                || (! $readyGroup && ($current->lt($item['not_before']) || $current->gt($tooLate)));

            if ($replace)
            {
                $item['delivery']->scheduled_for = $aligned;
                $item['delivery']->save();
                $cursor = $aligned->copy();
            } else
            {
                $cursor = $current->copy();
            }

            if ($remaining !== null)
            {
                $remaining--;
            }
        }

        return null;
    }

    /**
     * Check if this message can be sent to a specific contact based on the minimum hours between emails
     */
    public function canSendToContact(\App\Models\Contact $contact): bool
    {
        $hours = $this->gapHours();
        if ($hours <= 0)
        {
            return true;
        }

        $anchor = $this->latestMailMomentForContact($contact);
        if (! $anchor)
        {
            return true;
        }

        return now()->greaterThanOrEqualTo($anchor->copy()->addHours($hours));
    }

    /**
     * Get the next available time to send an email to a specific contact
     */
    public function getNextAvailableTimeForContact(\App\Models\Contact $contact): ?\Carbon\Carbon
    {
        $hours = $this->gapHours();
        if ($hours <= 0)
        {
            return now();
        }

        $anchor = $this->latestMailMomentForContact($contact);
        if (! $anchor)
        {
            return now();
        }

        return $anchor->copy()->addHours($hours);
    }

    /**
     * One grouped lookup per contact, instead of two queries each.
     *
     * @param  list<int>  $contactIds
     * @return array<int, Carbon>
     */
    private function nextAvailableByContactId(array $contactIds): array
    {
        $now = now();
        $available = [];
        foreach ($contactIds as $contactId)
        {
            $available[$contactId] = $now->copy();
        }

        $hours = $this->gapHours();
        if ($hours <= 0 || $contactIds === [])
        {
            return $available;
        }

        $latest = [];
        foreach (array_chunk($contactIds, 1000) as $chunk)
        {
            $sentRows = $this->restrictGapToSameSender(
                MessageDelivery::query()
                    ->where('team_id', $this->team_id)
                    ->whereIn('contact_id', $chunk)
                    ->whereNotNull('sent_at'),
            )
                ->groupBy('contact_id')
                ->selectRaw('contact_id, max(sent_at) as moment')
                ->get();
            foreach ($sentRows as $row)
            {
                $latest[(int) $row->contact_id] = Carbon::parse($row->moment);
            }

            $scheduledRows = $this->restrictGapToSameSender(
                MessageDelivery::query()
                    ->where('team_id', $this->team_id)
                    ->whereIn('contact_id', $chunk)
                    ->where('message_id', '<', $this->id)
                    ->whereNull('sent_at')
                    ->whereNotNull('scheduled_for')
                    ->whereHas('message', function ($query): void
                    {
                        $query->where('status_id', true);
                    }),
            )
                ->groupBy('contact_id')
                ->selectRaw('contact_id, max(scheduled_for) as moment')
                ->get();
            foreach ($scheduledRows as $row)
            {
                $contactId = (int) $row->contact_id;
                $moment = Carbon::parse($row->moment);
                if (! isset($latest[$contactId]) || $moment->gt($latest[$contactId]))
                {
                    $latest[$contactId] = $moment;
                }
            }
        }

        foreach ($latest as $contactId => $moment)
        {
            $available[$contactId] = $moment->copy()->addHours($hours);
        }

        return $available;
    }

    /**
     * Team setting when it was saved, otherwise this message's own hours.
     */
    public function gapHours(): int
    {
        if ($this->urgent)
        {
            return 0;
        }

        $override = $this->team?->mailerMinHoursOverride();
        if ($override !== null)
        {
            return $override;
        }

        return max(0, (int) $this->min_hours_between_emails);
    }

    public function allowsOpenTracking(): bool
    {
        return $this->allowsMailerFlag('mailer_enable_open_tracking', 'enable_open_tracking', true);
    }

    public function allowsClickTracking(): bool
    {
        return $this->allowsMailerFlag('mailer_enable_click_tracking', 'enable_click_tracking', true);
    }

    public function allowsUnsubscribe(): bool
    {
        return $this->allowsMailerFlag('mailer_show_unsubscribe', 'show_unsubscribe', true);
    }

    /**
     * Push a due delivery forward when this contact already has a closer email.
     */
    public function deferDeliveryOutsideGap(MessageDelivery $delivery): bool
    {
        $hours = $this->gapHours();
        if ($hours <= 0)
        {
            return false;
        }

        $next = null;
        $lastSent = $this->restrictGapToSameSender(
            MessageDelivery::query()
                ->where('contact_id', $delivery->contact_id)
                ->where('team_id', $this->team_id)
                ->where('id', '!=', $delivery->id)
                ->whereNotNull('sent_at'),
        )
            ->orderByDesc('sent_at')
            ->value('sent_at');

        if ($lastSent)
        {
            $afterSent = Carbon::parse($lastSent)->addHours($hours);
            if ($afterSent->isFuture())
            {
                $next = $afterSent;
            }
        }

        $earlier = $this->restrictGapToSameSender(
            MessageDelivery::query()
                ->where('contact_id', $delivery->contact_id)
                ->where('team_id', $this->team_id)
                ->where('id', '!=', $delivery->id)
                ->whereNull('sent_at')
                ->where('status_id', 1)
                ->whereHas('message', function ($query): void
                {
                    $query->where('status_id', true);
                }),
        )
            ->where(function ($query) use ($delivery): void
            {
                $query->where('scheduled_for', '<', $delivery->scheduled_for)
                    ->orWhere(function ($query) use ($delivery): void
                    {
                        $query->where('scheduled_for', $delivery->scheduled_for)
                            ->where('id', '<', $delivery->id);
                    });
            })
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->first();

        if ($earlier?->scheduled_for)
        {
            $afterEarlier = $earlier->scheduled_for->copy()->addHours($hours);
            if ($afterEarlier->lte(now()))
            {
                $afterEarlier = now()->addHours($hours);
            }
            if ($next === null || $afterEarlier->greaterThan($next))
            {
                $next = $afterEarlier;
            }
        }

        if ($next === null || $next->lte(now()))
        {
            return false;
        }

        $delivery->loadMissing('contact');
        $next = $this->alignScheduledTimeWithSendingSchedule($next, $delivery->contact);
        if ($next->lte(now()))
        {
            return false;
        }

        $delivery->forceFill(['scheduled_for' => $next])->save();

        return true;
    }

    /**
     * Last real send, or the latest pending slot on an older message.
     */
    public function latestMailMomentForContact(\App\Models\Contact $contact): ?Carbon
    {
        $sentAt = $this->restrictGapToSameSender(
            MessageDelivery::query()
                ->where('contact_id', $contact->id)
                ->where('team_id', $this->team_id)
                ->whereNotNull('sent_at'),
        )
            ->orderByDesc('sent_at')
            ->value('sent_at');

        $scheduledFor = $this->restrictGapToSameSender(
            MessageDelivery::query()
                ->where('contact_id', $contact->id)
                ->where('team_id', $this->team_id)
                ->where('message_id', '<', $this->id)
                ->whereNull('sent_at')
                ->whereNotNull('scheduled_for')
                ->whereHas('message', function ($query): void
                {
                    $query->where('status_id', true);
                }),
        )
            ->orderByDesc('scheduled_for')
            ->value('scheduled_for');

        $moments = [];
        if ($sentAt)
        {
            $moments[] = Carbon::parse($sentAt);
        }
        if ($scheduledFor)
        {
            $moments[] = Carbon::parse($scheduledFor);
        }
        if ($moments === [])
        {
            return null;
        }

        return collect($moments)->sortBy(fn (Carbon $moment): int => $moment->getTimestamp())->last();
    }

    private function restrictGapToSameSender(Builder $query): Builder
    {
        $ids = $this->sameSenderMessageIds();
        if ($ids !== null)
        {
            $query->whereIn('message_id', $ids);
        }

        return $query;
    }

    private function allowsMailerFlag(string $settingKey, string $column, bool $default): bool
    {
        $team = $this->team;
        if ($team && $team->hasMailerPreference($settingKey))
        {
            return (bool) $team->getSetting($settingKey);
        }

        if ($this->{$column} === null)
        {
            return $default;
        }

        return (bool) $this->{$column};
    }

    /**
     * Whether this message restricts sending days or intra-day sending hours.
     */
    public function hasSendingScheduleConstraints(): bool
    {
        return $this->send_allowed_weekdays !== null
            || ($this->send_window_start !== null && $this->send_window_end !== null);
    }

    /**
     * Normalize allowed ISO weekdays (Monday=1 … Sunday=7). Null in storage means unrestricted (all weekdays).
     *
     * @return array<int, int>
     */
    public function normalizedAllowedWeekdayIsos(): array
    {
        if ($this->send_allowed_weekdays === null || $this->send_allowed_weekdays === [])
        {
            return range(1, 7);
        }

        return array_values(array_unique(array_map('intval', $this->send_allowed_weekdays)));
    }

    public function sendingWindowConfigured(): bool
    {
        return $this->send_window_start !== null
            && $this->send_window_start !== ''
            && $this->send_window_end !== null
            && $this->send_window_end !== '';
    }

    public function minuteOfDay(Carbon $moment): int
    {
        return ($moment->hour * 60) + $moment->minute;
    }

    public function parseTimeToMinutes(string $time): int
    {
        [$h, $m] = array_pad(explode(':', $time), 2, 0);

        return ((int) $h * 60) + (int) $m;
    }

    public function momentIsWithinSendingWindow(Carbon $moment): bool
    {
        if (! $this->sendingWindowConfigured())
        {
            return true;
        }

        $nowM = $this->minuteOfDay($moment);
        $startM = $this->parseTimeToMinutes($this->send_window_start);
        $endM = $this->parseTimeToMinutes($this->send_window_end);

        return $nowM >= $startM && $nowM <= $endM;
    }

    /**
     * Adjust a candidate send time so it falls on an allowed weekday and within the daily window.
     * Team settings can skip weekends and use the contact's local business hours.
     */
    public function alignScheduledTimeWithSendingSchedule(Carbon $candidate, ?\App\Models\Contact $contact = null): Carbon
    {
        $this->loadMissing('team');
        $timezone = $this->sendingScheduleTimezone($contact);
        $appTimezone = (string) config('app.timezone');
        $t = $candidate->copy()->timezone($timezone);
        [$windowStart, $windowEnd] = $this->effectiveSendingWindow();
        $usesWindow = $windowStart !== null && $windowEnd !== null;
        $allowed = $this->effectiveAllowedWeekdayIsos();

        if ($allowed === range(1, 7) && ! $usesWindow)
        {
            return $candidate->copy()->timezone($appTimezone);
        }

        for ($i = 0; $i < 21; $i++)
        {
            if (! in_array((int) $t->isoWeekday(), $allowed, true))
            {
                $t->addDay();
                if ($usesWindow)
                {
                    $t->startOfDay()->setTimeFromTimeString($windowStart);
                }

                continue;
            }

            if (! $usesWindow)
            {
                return $t->copy()->timezone($appTimezone);
            }

            if ($this->momentIsInsideWindow($t, $windowStart, $windowEnd))
            {
                return $t->copy()->timezone($appTimezone);
            }

            $startM = $this->parseTimeToMinutes($windowStart);
            $m = $this->minuteOfDay($t);

            if ($m < $startM)
            {
                $t->setTimeFromTimeString($windowStart);

                return $t->copy()->timezone($appTimezone);
            }

            $t->addDay()->startOfDay();
            $t->setTimeFromTimeString($windowStart);
        }

        return $t->copy()->timezone($appTimezone);
    }

    /**
     * A due send that falls on a weekend or outside business hours waits for the next opening.
     */
    public function deferDeliveryOutsideSchedule(MessageDelivery $delivery): bool
    {
        $this->loadMissing('team');
        $delivery->loadMissing('contact');
        $scheduledFor = $delivery->scheduled_for;
        if ($scheduledFor && $this->scheduledMomentIsAllowed($scheduledFor, $delivery->contact))
        {
            return false;
        }

        $next = $this->alignScheduledTimeWithSendingSchedule($scheduledFor ?? now(), $delivery->contact);
        if ($next->lte(now()))
        {
            return false;
        }

        $delivery->forceFill(['scheduled_for' => $next])->save();

        return true;
    }

    public function scheduledMomentIsAllowed(Carbon $moment, ?\App\Models\Contact $contact = null): bool
    {
        $this->loadMissing('team');
        $local = $moment->copy()->timezone($this->sendingScheduleTimezone($contact));
        if (! in_array((int) $local->isoWeekday(), $this->effectiveAllowedWeekdayIsos(), true))
        {
            return false;
        }

        [$windowStart, $windowEnd] = $this->effectiveSendingWindow();
        if ($windowStart === null || $windowEnd === null)
        {
            return true;
        }

        return $this->momentIsInsideWindow($local, $windowStart, $windowEnd);
    }

    /**
     * @return array<int, int>
     */
    private function effectiveAllowedWeekdayIsos(): array
    {
        $allowed = $this->normalizedAllowedWeekdayIsos();
        if ($this->team?->mailerSkipsWeekends())
        {
            $allowed = array_values(array_filter(
                $allowed,
                fn (int $day): bool => $day >= 1 && $day <= 5,
            ));
        }

        return $allowed === [] ? [1, 2, 3, 4, 5] : $allowed;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function effectiveSendingWindow(): array
    {
        if ($this->team?->mailerUsesContactBusinessHours())
        {
            return [$this->team->mailerBusinessHoursStart(), $this->team->mailerBusinessHoursEnd()];
        }

        if ($this->sendingWindowConfigured())
        {
            return [(string) $this->send_window_start, (string) $this->send_window_end];
        }

        return [null, null];
    }

    private function sendingScheduleTimezone(?\App\Models\Contact $contact): string
    {
        if ($this->team?->mailerUsesContactBusinessHours())
        {
            $zone = $contact?->mailerTimezone();
            if (is_string($zone) && $zone !== '')
            {
                return $zone;
            }
        }

        return (string) config('app.timezone');
    }

    private function momentIsInsideWindow(Carbon $moment, string $start, string $end): bool
    {
        $nowM = $this->minuteOfDay($moment);

        return $nowM >= $this->parseTimeToMinutes($start) && $nowM <= $this->parseTimeToMinutes($end);
    }

    /**
     * Check if an error message indicates a critical system error
     */
    public static function isCriticalError(string $errorMessage): bool
    {
        $criticalPatterns = [
            // SPF Errors
            'SPF',
            '550 5.7.0',
            'domain is not configured with ORIGIN IP',
            '5.7.1 Service unavailable; Client host',

            // DNS Errors
            'DNS',
            'SERVFAIL',
            'NXDOMAIN',
            'Name or service not known',

            // Authentication Errors
            '535',
            'authentication',
            'login',
            'Invalid credentials',
            'Unauthorized',
            'API key',

            // Mail server errors
            'Connection refused',
            'Connection timed out',
            'timed out',
            'Host not found',
            'Mail server temporarily rejected',
            'Relay access denied',
        ];

        foreach ($criticalPatterns as $pattern)
        {
            if (stripos($errorMessage, $pattern) !== false)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * The relay rejected this message as spam. One hit pauses the burst.
     * An hourly probe then tries a single send, and an accepted probe resumes the queue.
     * A connection error that only names the relay host is not a spam verdict.
     */
    public static function isProviderSpamRejection(string $errorMessage): bool
    {
        $lower = mb_strtolower($errorMessage);

        foreach (self::PROVIDER_SPAM_MARKERS as $marker)
        {
            if (str_contains($lower, $marker))
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Count recent critical errors for this message (last 10 minutes)
     */
    public function getRecentCriticalErrorsCount(): int
    {
        return MessageDelivery::where('message_id', $this->id)
            ->where('status_id', 4) // error status
            ->where('updated_at', '>=', now()->subMinutes(10))
            ->count();
    }

    /**
     * Check if campaign should be paused due to critical errors
     */
    public function shouldPauseForErrors(): bool
    {
        $recentErrors = $this->getRecentCriticalErrorsCount();
        $threshold = 3; // Pause after 3+ critical errors in 10 minutes

        return $recentErrors >= $threshold;
    }

    /**
     * Pause campaign due to critical errors
     */
    public function pauseWithReason(string $reason): void
    {
        $this->update([
            'status_id' => 0,
            'pause_reason' => $reason,
        ]);
    }

    /**
     * Text shown while paused. A spam pause keeps probing one send per hour.
     */
    public function pauseReasonText(): ?string
    {
        $reason = $this->pause_reason;
        if (! is_string($reason) || $reason === '')
        {
            return null;
        }

        if ($reason === self::PAUSE_REASON_SPAM)
        {
            return $reason.' Se prueba un envío por hora y, si el proveedor lo acepta, se reanuda.';
        }

        return $reason;
    }

    /**
     * The provider accepted the hourly probe. Resume and rebuild the pending queue at the current pace.
     */
    public function resumeAfterAcceptedSpamProbe(): void
    {
        if ($this->pause_reason !== self::PAUSE_REASON_SPAM)
        {
            return;
        }

        $this->update([
            'status_id' => 1,
            'pause_reason' => null,
        ]);

        \App\Jobs\ResumeMessageCampaign::dispatch($this->id);
    }

    public function pauseForErrors(string $reason = self::PAUSE_REASON_ERRORS): void
    {
        $this->pauseWithReason($reason);

        \Log::warning('📛 Campaign paused automatically', [
            'message_id' => $this->id,
            'message_name' => $this->name,
            'team_id' => $this->team_id,
            'reason' => $reason,
            'recent_errors' => $this->getRecentCriticalErrorsCount(),
        ]);
    }

    /**
     * Handle a critical error from a delivery
     */
    public function handleCriticalError(string $errorMessage, ?int $deliveryId = null): void
    {
        if (self::isProviderSpamRejection($errorMessage))
        {
            if ($this->status_id)
            {
                $this->pauseForErrors(self::PAUSE_REASON_SPAM);
            }

            return;
        }

        if (! $this->isCriticalError($errorMessage))
        {
            return;
        }

        \Log::error('🚨 Critical error detected in campaign', [
            'message_id' => $this->id,
            'message_name' => $this->name,
            'delivery_id' => $deliveryId,
            'error' => $errorMessage,
            'recent_errors_before' => $this->getRecentCriticalErrorsCount(),
        ]);

        // Check if we should pause after this error
        if ($this->shouldPauseForErrors())
        {
            $this->pauseForErrors(self::PAUSE_REASON_ERRORS);
        }
    }
}
