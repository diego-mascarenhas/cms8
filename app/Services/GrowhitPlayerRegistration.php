<?php

namespace App\Services;

use App\Enums\GrowhitDepartmentKey;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\User;
use App\Notifications\GrowhitGameAccess;
use App\Services\Billing\AiWallet;
use App\Support\DemoTeam;
use App\Support\GrowhitGameMail;
use App\Support\JetstreamTeamRoleSynchronizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class GrowhitPlayerRegistration
{
    public function __construct(
        private TeamSnapshotService $snapshots,
        private AiWallet $wallet,
        private GameExperienceService $experience,
        private GrowhitDepartmentService $departments,
        private JetstreamTeamRoleSynchronizer $roles,
    ) {}

    public function capture(string $email, ?int $referrerId = null, ?string $gameUrl = null, array $extra = []): void
    {
        $email = Str::lower(trim($email));
        $team = Team::query()->find(config('growhit.lead_team_id'));
        abort_unless($team, 424);
        $kind = (string) ($extra['kind'] ?? ($referrerId ? 'referral' : 'access'));
        $cooldown = 'growhit:game:send:'.hash('sha256', $email.':'.$kind.':'.($referrerId ?? ($extra['inviterId'] ?? 0)));
        if (! Cache::add($cooldown, true, 60))
        {
            return;
        }

        try
        {
            $source = match ($kind)
            {
                'referral' => 'Growhit Game referral',
                'teammate' => 'Growhit Game teammate',
                default => 'Growhit Game',
            };
            $contact = Contact::query()->where('team_id', $team->id)->whereRaw('LOWER(email) = ?', [$email])->first();
            if (! $contact)
            {
                $contact = Contact::query()->create([
                    'team_id' => $team->id, 'name' => $email, 'email' => $email,
                    'status_id' => ContactStatus::query()->where('name', 'Lead')->firstOrFail()->id,
                    'creator_id' => $team->user_id, 'responsible_id' => $team->user_id,
                    'data' => ['source' => $source],
                ]);
            }
            $hash = bin2hex(random_bytes(32));
            $payload = array_filter([
                'email' => $email,
                'contactId' => $contact->id,
                'kind' => $kind,
                'referrerId' => $referrerId,
                'inviterId' => $extra['inviterId'] ?? $referrerId,
                'teamId' => $extra['teamId'] ?? null,
                'teamName' => $extra['teamName'] ?? null,
                'departmentId' => $extra['departmentId'] ?? null,
                'positionName' => $extra['positionName'] ?? null,
                'areaName' => $extra['areaName'] ?? null,
                'hours' => $extra['hours'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');
            Cache::put($this->linkKey($hash), $payload, now()->addMinutes(30));
            $link = $this->accessLink($hash, $gameUrl);
            $inviterId = (int) ($payload['inviterId'] ?? 0);
            $inviter = $inviterId > 0 ? User::query()->find($inviterId) : null;
            Notification::route('mail', $email)->notifyNow(new GrowhitGameAccess(
                $link,
                $kind,
                $inviter?->name,
                $payload['teamName'] ?? null,
                $payload['positionName'] ?? null,
                $payload['areaName'] ?? null,
            ));
        } catch (\Throwable $error)
        {
            Cache::forget($cooldown);
            throw $error;
        }
    }

    public function recommend(User $referrer, string $email, ?string $gameUrl = null): void
    {
        $email = Str::lower(trim($email));
        abort_if($email === Str::lower((string) $referrer->email), 422, 'No podés recomendarte a vos mismo.');
        $this->capture($email, $referrer->id, $gameUrl, [
            'kind' => 'referral',
            'inviterId' => $referrer->id,
        ]);
    }

    public function inviteTeammate(
        User $inviter,
        string $email,
        int $departmentId,
        string $positionName,
        float $hours,
        ?string $gameUrl = null,
    ): void {
        $email = Str::lower(trim($email));
        $team = $inviter->currentTeam;
        abort_unless($team, 422, 'Elegí un equipo activo.');
        Gate::forUser($inviter)->authorize('addTeamMember', $team);
        abort_if($email === Str::lower((string) $inviter->email), 422, 'No podés invitarte a vos mismo.');
        abort_if($team->hasUserWithEmail($email), 422, 'Esta persona ya está en el equipo.');

        $catalog = $this->departments->catalog($team);
        abort_unless($catalog->has($departmentId), 422, 'Elegí un área válida del equipo.');
        $department = EnterpriseDepartment::query()->findOrFail($departmentId);

        $this->capture($email, null, $gameUrl, [
            'kind' => 'teammate',
            'inviterId' => $inviter->id,
            'teamId' => $team->id,
            'teamName' => $team->name,
            'departmentId' => $department->id,
            'positionName' => trim($positionName),
            'areaName' => $department->name,
            'hours' => $hours,
        ]);
    }

    /** Build an email-safe invite URL that opens the same game origin that requested the link. */
    private function accessLink(string $hash, ?string $gameUrl = null): string
    {
        $fallback = GrowhitGameMail::gameUrl();
        $candidate = rtrim((string) ($gameUrl ?: $fallback), '/');
        $allowed = collect(config('frontend_apps.brands.growhit.urls', []))
            ->filter(fn ($url) => is_string($url) && $url !== '')
            ->map(fn (string $url) => rtrim($url, '/'))
            ->push($fallback)
            ->unique();

        $origin = $allowed->contains($candidate) ? $candidate : $fallback;
        $host = strtolower((string) (parse_url($candidate, PHP_URL_HOST) ?: ''));
        $localHost = str_ends_with($host, '.test') || in_array($host, ['localhost', '127.0.0.1'], true);

        if ($localHost && ! GrowhitGameMail::allowsLocalGameOrigin())
        {
            $origin = $fallback;
        } elseif (! $allowed->contains($candidate) && GrowhitGameMail::allowsLocalGameOrigin() && $localHost)
        {
            $origin = $candidate;
        }

        return $origin.'/?registro='.$hash;
    }

    private function linkKey(string $hash): string
    {
        return 'growhit:game:register:'.hash('sha256', $hash);
    }

    /**
     * @return array{
     *     email: string,
     *     contactId: int,
     *     kind?: string,
     *     referrerId?: int,
     *     inviterId?: int,
     *     teamId?: int,
     *     teamName?: string,
     *     departmentId?: int,
     *     positionName?: string,
     *     areaName?: string,
     *     hours?: float|int|string
     * }
     */
    public function pending(string $hash): array
    {
        $pending = Cache::get($this->linkKey($hash));
        abort_unless($pending, 410);

        return $pending;
    }

    public function complete(array $profile, \Closure $create): User
    {
        $key = $this->linkKey($profile['hash']);

        return Cache::lock($key.':lock', 60)->block(3, function () use ($profile, $create, $key): User
        {
            $pending = $this->pending($profile['hash']);
            $email = $pending['email'];
            abort_if(User::query()->whereRaw('LOWER(email) = ?', [$email])->exists(), 409);
            $demo = $this->demoTeam();
            $user = (new User)->getConnection()->transaction(function () use ($profile, $create, $demo, $email, $pending): User
            {
                $user = $create($email);
                $user->forceFill(['email_verified_at' => now()])->save();
                if (($pending['kind'] ?? '') === 'teammate')
                {
                    $this->joinInvitedTeam($user, $pending, $profile['avatar'] ?? null);
                } else
                {
                    $this->setup($user, $demo, $profile['position'], $profile['avatar']);
                }
                $contact = Contact::query()->where('team_id', config('growhit.lead_team_id'))
                    ->where('email', $email)->where('name', $email)->find($pending['contactId']);
                if ($contact && in_array($contact->data->source ?? null, [
                    'Growhit Game', 'Growhit Game referral', 'Growhit Game teammate',
                ], true))
                {
                    $contact->update([
                        'name' => $profile['firstName'],
                        'surname' => $profile['lastName'],
                        'title' => $pending['positionName'] ?? $profile['position'],
                    ]);
                }

                return $user;
            });
            if (($pending['kind'] ?? '') !== 'teammate')
            {
                $this->rewardReferral($pending, $user);
            }
            Cache::forget($key);

            return $user;
        });
    }

    /** Redeem a referral or teammate invite when an existing player logs in with the hash. */
    public function acceptInvite(string $hash, User $invitee): void
    {
        $key = $this->linkKey($hash);
        Cache::lock($key.':lock', 60)->block(3, function () use ($invitee, $key): void
        {
            $pending = Cache::get($key);
            if (! $pending)
            {
                return;
            }
            abort_unless(Str::lower((string) $invitee->email) === Str::lower($pending['email']), 403);
            if (($pending['kind'] ?? '') === 'teammate')
            {
                $this->joinInvitedTeam($invitee, $pending);
            } else
            {
                $this->rewardReferral($pending, $invitee);
            }
            Cache::forget($key);
        });
    }

    /** @param  array{email: string, contactId: int, referrerId?: int}  $pending */
    private function rewardReferral(array $pending, User $invitee): void
    {
        $referrerId = (int) ($pending['referrerId'] ?? 0);
        if ($referrerId < 1 || $referrerId === (int) $invitee->id)
        {
            return;
        }
        $referrer = User::query()->find($referrerId);
        if (! $referrer?->current_team_id || ! $invitee->current_team_id)
        {
            return;
        }

        $credits = max(0, (int) config('growhit.referral_credits', 50));
        $subject = 'referral:'.$referrerId.':'.Str::lower($pending['email']);
        if ($credits > 0)
        {
            $this->wallet->grantBonus((int) $invitee->current_team_id, $credits, 'game-referral:invitee:'.$subject, $invitee->id);
            $this->wallet->grantBonus((int) $referrer->current_team_id, $credits, 'game-referral:referrer:'.$subject, $referrer->id);
        }
        $this->experience->award((int) $referrer->current_team_id, $referrer->id, 'referral_joined', $subject);
    }

    /** @param  array{teamId?: int, departmentId?: int, positionName?: string, hours?: float|int|string}  $pending */
    private function joinInvitedTeam(User $user, array $pending, ?array $avatar = null): void
    {
        $team = Team::query()->findOrFail((int) ($pending['teamId'] ?? 0));
        if (! $team->hasUser($user))
        {
            $team->users()->attach($user->id, ['role' => 'employee']);
            $this->roles->sync($user, 'employee');
        }
        $user->switchTeam($team);

        $departmentId = (int) ($pending['departmentId'] ?? 0);
        $title = trim((string) ($pending['positionName'] ?? 'Colaborador'));
        $hours = (float) ($pending['hours'] ?? 8);
        abort_unless($departmentId > 0 && $title !== '', 422, 'La invitación del puesto está incompleta.');

        $exists = EnterpriseOrganization::query()
            ->where('team_id', $team->id)
            ->where('department_id', $departmentId)
            ->where('responsible_id', $user->id)
            ->where('name', $title)
            ->exists();
        if (! $exists)
        {
            $order = (int) EnterpriseOrganization::query()
                ->where('team_id', $team->id)
                ->where('department_id', $departmentId)
                ->max('order');
            EnterpriseOrganization::query()->create([
                'team_id' => $team->id,
                'department_id' => $departmentId,
                'name' => $title,
                'description' => $title,
                'responsible_id' => $user->id,
                'time_allocation' => rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.').' h semanales',
                'order' => $order + 1,
            ]);
        }

        if (is_array($avatar))
        {
            $this->snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_AVATAR, ['avatar' => $avatar], 'player:'.$user->id);
        }

        $demo = $this->demoTeam();
        if (! $demo->hasUser($user))
        {
            $demo->users()->attach($user->id, ['role' => 'guest']);
        }
    }

    private function demoTeam(): Team
    {
        $demo = Team::query()->where('name', DemoTeam::TEAM_NAME);
        $ids = config('registration.demo_team_ids', []);
        if ($ids !== [])
        {
            $demo->whereKey($ids);
        } else
        {
            $demo->whereHas('owner', fn ($owner) => $owner->whereIn('email', DemoTeam::ADMIN_EMAILS));
        }
        $team = $demo->oldest('id')->first();
        abort_unless($team, 424, 'El equipo Demo no está configurado.');

        return $team;
    }

    private function setup(User $user, Team $demo, string $position, array $avatar): void
    {
        $teamId = $user->current_team_id;
        $department = GrowhitDepartmentKey::Direction;
        $direction = EnterpriseDepartment::query()->whereNull('team_id')->where('key', $department->value)->first()
            ?? EnterpriseDepartment::query()->create([
                'team_id' => $teamId, 'name' => $department->label(),
                'icon' => $department->icon(), 'color' => $department->color(),
            ]);

        EnterpriseOrganization::query()->create([
            'team_id' => $teamId, 'department_id' => $direction->id,
            'name' => $position, 'description' => $position,
            'responsible_id' => $user->id, 'time_allocation' => 'Sin definir', 'order' => 1,
        ]);
        $this->snapshots->store($teamId, TeamSnapshot::TYPE_GROWHIT_AVATAR, ['avatar' => $avatar], 'player:'.$user->id);
        $demo->users()->attach($user->id, ['role' => 'guest']);
    }
}
