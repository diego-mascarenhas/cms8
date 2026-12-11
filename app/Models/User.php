<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Image;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use HasRoles {
        hasRole as spatieHasRole;
        hasPermissionTo as spatieHasPermissionTo;
    }
    use HasTeams;
    use Notifiable;
    use SoftDeletes;
    use TwoFactorAuthenticatable;

    /**
     * The relationships that should always be loaded.
     *
     * @var array
     *            Note: currentTeam is not included here as it's an accessor from Jetstream,
     *            not a direct relationship. It should be loaded explicitly where needed.
     *            Note: Removed global eager loading of roles and teams to prevent conflicts
     *            with explicit eager loading in DataTables and other queries.
     */
    // protected $with = ['roles', 'teams'];

    /**
     * The attributes that should be mutated to dates.
     *
     * @var array
     */
    protected $dates = ['deleted_at'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name', 'phone', 'email', 'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'voice_sample_path',
        'voice_speaker_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone' => 'integer',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Size (width and height) used when cropping profile photos to square.
     */
    protected static int $profilePhotoCropSize = 512;

    /**
     * Whether the user may access billing & budgeting features (invoices, payments,
     * income/expense, fares, fiscal companies, finance, subscriptions, project budgets).
     *
     * Collaborators are scoped to operational work (tasks, project budgets they can see,
     * contacts and clients) and are excluded from team billing and infrastructure.
     */
    public function canAccessBilling(): bool
    {
        if ($this->actsAsClientOnTeam($this->currentTeam))
        {
            return false;
        }

        if ($this->hasAnyRole(['admin', 'root']))
        {
            return true;
        }

        $team = $this->currentTeam;
        if (! $team instanceof Team || $this->ownsTeam($team))
        {
            // Owner shortcut in hasTeamRole('admin') would otherwise grant billing
            // to collaborators who only own a personal team.
            return false;
        }

        return $this->hasTeamRole($team, 'admin');
    }

    public function isMarketing(): bool
    {
        return $this->hasRole('marketing');
    }

    /**
     * Marketing sees a contact directory (name, email, phone) without CRM or billing tabs.
     */
    public function seesFullContactProfile(): bool
    {
        return ! $this->isMarketing();
    }

    /**
     * Cross-team Stripe usage drafts on the dashboard (platform ops).
     * Spatie root alone is not enough: hide when the current membership is guest/client/etc.
     */
    public function canSeeCrossTeamUsageBilling(?Team $team = null): bool
    {
        if (! $this->hasRole('root'))
        {
            return false;
        }

        $team ??= $this->currentTeam;

        if (! $team instanceof Team)
        {
            return false;
        }

        if ($this->ownsTeam($team))
        {
            return true;
        }

        $membershipRole = $this->teamRole($team)?->key;

        return in_array($membershipRole, ['root', 'admin'], true);
    }

    /**
     * End-customer membership on this team, even if the user is Spatie admin
     * of a personal Humano workspace.
     */
    public function actsAsClientOnTeam(?Team $team): bool
    {
        if ($this->spatieHasRole('root'))
        {
            return false;
        }

        if (! $team instanceof Team)
        {
            return $this->spatieHasRole('client');
        }

        if ($this->ownsTeam($team))
        {
            return false;
        }

        return $this->hasTeamRole($team, 'client');
    }

    /**
     * Spatie role, ignoring the client membership of the current team.
     * The team switcher uses this so a workspace admin can leave a client team.
     *
     * @param  string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection|\BackedEnum  $roles
     */
    public function hasGlobalRole(mixed $roles, ?string $guard = null): bool
    {
        return $this->spatieHasRole($roles, $guard);
    }

    /**
     * Role name the API should report for the current team.
     * A workspace admin who is only a client here is reported as client.
     */
    public function effectiveRoleName(string $fallback = 'user'): string
    {
        if ($this->actsAsClientOnTeam($this->currentTeam))
        {
            return 'client';
        }

        $name = $this->roles->first()->name ?? null;

        return is_string($name) && $name !== '' ? $name : $fallback;
    }

    /**
     * A workspace admin who is only a client of the current team must not keep
     * that workspace's staff role. Spatie roles are global; membership is not.
     *
     * @param  string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection|\BackedEnum  $roles
     */
    public function hasRole($roles, ?string $guard = null): bool
    {
        if ($this->constrainsAuthorizationToClientMembership())
        {
            return $this->hasRoleWhileActingAsClient($roles);
        }

        return $this->spatieHasRole($roles, $guard);
    }

    /**
     * @param  string|int|\Spatie\Permission\Contracts\Permission|\BackedEnum  $permission
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if (! $this->constrainsAuthorizationToClientMembership())
        {
            return $this->spatieHasPermissionTo($permission, $guardName);
        }

        try
        {
            $resolved = $this->filterPermission($permission, $guardName);
            $guard = $resolved->guard_name ?? $guardName ?? $this->getDefaultGuardName();
            $clientRole = Role::findByName('client', $guard);
        } catch (PermissionDoesNotExist|RoleDoesNotExist)
        {
            return false;
        }

        return $clientRole->hasPermissionTo($resolved);
    }

    private function constrainsAuthorizationToClientMembership(): bool
    {
        return $this->actsAsClientOnTeam($this->currentTeam);
    }

    /**
     * @param  string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection|\BackedEnum  $roles
     */
    private function hasRoleWhileActingAsClient(mixed $roles): bool
    {
        if ($roles instanceof \BackedEnum)
        {
            $roles = $roles->value;
        }

        if (is_string($roles) && str_contains($roles, '|'))
        {
            $roles = explode('|', $roles);
        }

        if (is_string($roles))
        {
            return $roles === 'client';
        }

        if ($roles instanceof Role)
        {
            return $roles->name === 'client';
        }

        if ($roles instanceof \Illuminate\Support\Collection)
        {
            return $roles->contains(fn ($role): bool => ($role->name ?? null) === 'client');
        }

        if (is_array($roles))
        {
            foreach ($roles as $role)
            {
                if ($this->hasRoleWhileActingAsClient($role))
                {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the user may access infrastructure modules (servers, hosting, domains).
     */
    public function canAccessInfrastructure(): bool
    {
        return $this->hasAnyRole(['admin', 'root']);
    }

    /**
     * Single answer to "may this user administer the team?".
     * Spatie roles are global, so admin of another workspace is not admin here.
     * Team settings, the Assistant panel and user management share this check.
     */
    public function canManageTeam(?Team $team): bool
    {
        if ($this->spatieHasRole('root'))
        {
            return true;
        }

        if (! $team instanceof Team)
        {
            return false;
        }

        if ($this->ownsTeam($team))
        {
            return true;
        }

        return $this->belongsToTeam($team) && $this->hasTeamRole($team, 'admin');
    }

    /**
     * Membership role on this team. The owner is admin here.
     * The global Spatie role is not this team's role.
     */
    public function roleOnTeam(?Team $team): ?string
    {
        if (! $team instanceof Team)
        {
            return null;
        }

        if ($this->ownsTeam($team))
        {
            return 'admin';
        }

        if (! $this->belongsToTeam($team))
        {
            return null;
        }

        $key = $this->teamRole($team)?->key;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Whether this team's membership is one of the given roles.
     * A Spatie admin of another workspace does not match admin here.
     *
     * @param  string|array<int, string>  $roles
     */
    public function hasRoleOnTeam(?Team $team, string|array $roles): bool
    {
        $wanted = array_values((array) $roles);

        if (in_array('root', $wanted, true) && $this->spatieHasRole('root'))
        {
            return true;
        }

        if (! $team instanceof Team)
        {
            return false;
        }

        if ($this->actsAsClientOnTeam($team))
        {
            return in_array('client', $wanted, true);
        }

        $role = $this->roleOnTeam($team);

        return is_string($role) && in_array($role, $wanted, true);
    }

    /**
     * Staff on this team. Client membership is never staff, even with a global admin role.
     */
    public function isStaffOnTeam(?Team $team): bool
    {
        return $this->hasRoleOnTeam($team, [
            'root',
            'admin',
            'editor',
            'collaborator',
            'developer',
            'technical',
            'marketing',
            'employee',
        ]);
    }

    /**
     * Update the user's profile photo. Crops to a square (center) before storing
     * so the image is never deformed in the UI.
     */
    public function updateProfilePhoto(UploadedFile $photo, $storagePath = 'profile-photos'): void
    {
        $croppedPath = $this->cropPhotoToSquare($photo);

        $fileToStore = $croppedPath
            ? new UploadedFile($croppedPath, $photo->getClientOriginalName(), $photo->getClientMimeType(), 0, true)
            : $photo;

        tap($this->profile_photo_path, function ($previous) use ($fileToStore, $storagePath)
        {
            $this->forceFill([
                'profile_photo_path' => $fileToStore->storePublicly(
                    $storagePath,
                    ['disk' => $this->profilePhotoDisk()],
                ),
            ])->save();

            if ($previous)
            {
                Storage::disk($this->profilePhotoDisk())->delete($previous);
            }
        });

        if ($croppedPath && file_exists($croppedPath))
        {
            @unlink($croppedPath);
        }
    }

    public function updateVoiceSample(UploadedFile $sample): void
    {
        $extension = strtolower($sample->getClientOriginalExtension() ?: 'mp3');

        tap($this->voice_sample_path, function ($previous) use ($sample, $extension)
        {
            $stored = $sample->storeAs(
                'voice-samples/'.$this->id,
                'sample.'.$extension,
                'local',
            );

            $this->forceFill([
                'voice_sample_path' => $stored,
                'voice_speaker_id' => null,
            ])->save();

            if (is_string($previous) && $previous !== '' && $previous !== $stored)
            {
                Storage::disk('local')->delete($previous);
            }
        });
    }

    public function deleteVoiceSample(): void
    {
        if (is_string($this->voice_sample_path) && $this->voice_sample_path !== '')
        {
            Storage::disk('local')->delete($this->voice_sample_path);
        }

        $this->forceFill([
            'voice_sample_path' => null,
            'voice_speaker_id' => null,
        ])->save();
    }

    public function updateCoverPhoto(UploadedFile $photo): void
    {
        $prepared = $this->cropCoverPhoto($photo);
        $fileToStore = $prepared
            ? new UploadedFile($prepared, $photo->getClientOriginalName(), 'image/jpeg', 0, true)
            : $photo;

        tap($this->cover_photo_path, function ($previous) use ($fileToStore)
        {
            $this->forceFill([
                'cover_photo_path' => $fileToStore->storePublicly(
                    'cover-photos',
                    ['disk' => $this->profilePhotoDisk()],
                ),
            ])->save();

            if ($previous)
            {
                Storage::disk($this->profilePhotoDisk())->delete($previous);
            }
        });

        if ($prepared && file_exists($prepared))
        {
            @unlink($prepared);
        }
    }

    public function deleteCoverPhoto(): void
    {
        if (! $this->cover_photo_path)
        {
            return;
        }

        Storage::disk($this->profilePhotoDisk())->delete($this->cover_photo_path);
        $this->forceFill(['cover_photo_path' => null])->save();
    }

    protected function cropCoverPhoto(UploadedFile $photo): ?string
    {
        try
        {
            $tempPath = $photo->getRealPath();

            if (! is_string($tempPath) || $tempPath === '')
            {
                return null;
            }

            $info = @getimagesize($tempPath);

            // Already framed by the client editor — keep the user's crop.
            if (is_array($info) && ($info[0] ?? 0) === 1600 && ($info[1] ?? 0) === 480)
            {
                return null;
            }

            $tempCropped = sys_get_temp_dir().'/cover_photo_'.uniqid().'.jpg';

            Image::load($tempPath)
                ->fit(Fit::Crop, 1600, 480)
                ->save($tempCropped);

            return $tempCropped;
        } catch (\Throwable)
        {
            return null;
        }
    }

    /**
     * Crop the uploaded photo to a square (center crop). Returns path to temp file or null on failure.
     *
     * @return string|null Path to temporary cropped file, or null if crop failed
     */
    protected function cropPhotoToSquare(UploadedFile $photo): ?string
    {
        try
        {
            $size = static::$profilePhotoCropSize;

            $tempPath = $photo->getRealPath();
            if (! is_string($tempPath) || $tempPath === '')
            {
                return null;
            }

            $info = @getimagesize($tempPath);
            if (is_array($info) && ($info[0] ?? 0) <= $size && ($info[1] ?? 0) <= $size)
            {
                return null;
            }

            $ext = $photo->getClientOriginalExtension() ?: 'jpg';
            $tempCropped = sys_get_temp_dir().'/profile_photo_'.uniqid().'.'.strtolower($ext);

            Image::load($tempPath)
                ->fit(Fit::Crop, $size, $size)
                ->save($tempCropped);

            return $tempCropped;
        } catch (\Throwable)
        {
            return null;
        }
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'category_user', 'user_id', 'category_id');
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'team_user')
            ->withPivot(['role'])
            ->withTimestamps();
    }

    public function clients()
    {
        return $this->hasMany(Enterprise::class, 'assigned_to', 'id');
    }

    public function externalAccounts(): HasMany
    {
        return $this->hasMany(ExternalAccount::class);
    }

    /**
     * Get the conversations associated with this user's phone number
     */
    public function conversations()
    {
        return $this->hasMany(Conversation::class, 'from', 'phone');
    }

    public function projects()
    {
        return $this->hasMany(Project::class, 'responsible_id');
    }

    /**
     * Get associated contact record
     */
    public function contact()
    {
        return $this->hasOne(Contact::class);
    }

    public function dailyPerformanceInsights()
    {
        return $this->hasMany(UserDailyPerformanceInsight::class);
    }

    /**
     * Personal IMAP mailboxes owned by this user (any team).
     */
    public function personalMailboxes()
    {
        return $this->hasMany(Mailbox::class);
    }

    /**
     * Prefer first personal mailbox username for insight delivery; fall back to login email.
     */
    public function insightDeliveryEmail(): ?string
    {
        $personalUsername = $this->personalMailboxes()
            ->orderBy('name')
            ->value('username');

        $candidate = strtolower(trim((string) ($personalUsername ?? '')));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL))
        {
            return $candidate;
        }

        $login = strtolower(trim((string) ($this->email ?? '')));

        return $login !== '' && filter_var($login, FILTER_VALIDATE_EMAIL) ? $login : null;
    }

    /**
     * Digits-only WhatsApp number for follow-up channels (null when unset).
     */
    public function whatsappFollowUpDigits(): ?string
    {
        if ($this->phone === null || $this->phone === '')
        {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $this->phone);

        return is_string($digits) && $digits !== '' ? $digits : null;
    }

    /**
     * Configure activity log options
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'phone'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
