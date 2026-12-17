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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class GrowhitPlayerRegistration
{
    public function __construct(
        private TeamSnapshotService $snapshots,
        private AiWallet $wallet,
        private GameExperienceService $experience,
    ) {}

    public function capture(string $email, ?int $referrerId = null, ?string $gameUrl = null): void
    {
        $email = Str::lower(trim($email));
        $team = Team::query()->find(config('growhit.lead_team_id'));
        abort_unless($team, 424);
        $cooldown = 'growhit:game:send:'.hash('sha256', $email.':'.($referrerId ?? 0));
        if (! Cache::add($cooldown, true, 60))
        {
            return;
        }

        try
        {
            $contact = Contact::query()->where('team_id', $team->id)->whereRaw('LOWER(email) = ?', [$email])->first();
            if (! $contact)
            {
                $contact = Contact::query()->create([
                    'team_id' => $team->id, 'name' => $email, 'email' => $email,
                    'status_id' => ContactStatus::query()->where('name', 'Lead')->firstOrFail()->id,
                    'creator_id' => $team->user_id, 'responsible_id' => $team->user_id,
                    'data' => ['source' => $referrerId ? 'Growhit Game referral' : 'Growhit Game'],
                ]);
            }
            $hash = bin2hex(random_bytes(32));
            $payload = ['email' => $email, 'contactId' => $contact->id];
            if ($referrerId)
            {
                $payload['referrerId'] = $referrerId;
            }
            Cache::put($this->linkKey($hash), $payload, now()->addMinutes(30));
            $link = $this->accessLink($hash, $gameUrl);
            Notification::route('mail', $email)->notifyNow(new GrowhitGameAccess($link));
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
        $this->capture($email, $referrer->id, $gameUrl);
    }

    /** Build an email-safe invite URL that opens the same game origin that requested the link. */
    private function accessLink(string $hash, ?string $gameUrl = null): string
    {
        $fallback = rtrim((string) config('growhit.game_url', 'https://play.growhit.net'), '/');
        $candidate = rtrim((string) ($gameUrl ?: $fallback), '/');
        $allowed = collect(config('frontend_apps.brands.growhit.urls', []))
            ->filter(fn ($url) => is_string($url) && $url !== '')
            ->map(fn (string $url) => rtrim($url, '/'))
            ->push($fallback)
            ->unique();

        $origin = $allowed->contains($candidate) ? $candidate : $fallback;
        if (! $allowed->contains($candidate) && app()->environment('local', 'testing'))
        {
            $host = parse_url($candidate, PHP_URL_HOST) ?: '';
            if (str_ends_with($host, '.test') || in_array($host, ['localhost', '127.0.0.1'], true))
            {
                $origin = $candidate;
            }
        }

        return $origin.'/?registro='.$hash;
    }

    private function linkKey(string $hash): string
    {
        return 'growhit:game:register:'.hash('sha256', $hash);
    }

    /** @return array{email: string, contactId: int, referrerId?: int} */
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
                $this->setup($user, $demo, $profile['position'], $profile['avatar']);
                $contact = Contact::query()->where('team_id', config('growhit.lead_team_id'))
                    ->where('email', $email)->where('name', $email)->find($pending['contactId']);
                if ($contact && in_array($contact->data->source ?? null, ['Growhit Game', 'Growhit Game referral'], true))
                {
                    $contact->update(['name' => $profile['firstName'], 'surname' => $profile['lastName'], 'title' => $profile['position']]);
                }

                return $user;
            });
            $this->rewardReferral($pending, $user);
            Cache::forget($key);

            return $user;
        });
    }

    /** Redeem a referral invite when an existing player logs in with the hash. */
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
            $this->rewardReferral($pending, $invitee);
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
