<?php

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

class AssignableTeamUsers
{
    /**
     * Staff-like team membership roles that can be assigned as project/task responsible.
     * Matches Jetstream pivot roles (team_user.role), not global Spatie roles.
     * Spatie roles are global (permission.teams=false), so a B2B2C client from another
     * workspace may still hold Spatie "admin" while their pivot role here is "client".
     *
     * @var list<string>
     */
    public const ROLES = [
        'root',
        'admin',
        'collaborator',
        'editor',
        'marketing',
        'developer',
        'technical',
        'employee',
    ];

    /**
     * Team members that can be assigned work (excludes client portal users).
     *
     * @return Collection<int, User>
     */
    public static function forTeam(Team $team): Collection
    {
        $ownerId = (int) $team->user_id;

        return $team->allUsers()
            ->filter(function (User $teamUser) use ($ownerId)
            {
                if ($ownerId > 0 && (int) $teamUser->id === $ownerId)
                {
                    return true;
                }

                $pivotRole = $teamUser->membership->role ?? null;

                return is_string($pivotRole) && in_array($pivotRole, self::ROLES, true);
            })
            ->unique('id')
            ->sortBy([
                fn (User $teamUser): int => ($ownerId > 0 && (int) $teamUser->id === $ownerId) ? 0 : 1,
                fn (User $teamUser): string => mb_strtolower($teamUser->name),
            ])
            ->values();
    }

    /**
     * @return Collection<int|string, string> id => name
     */
    public static function optionsForTeam(Team $team): Collection
    {
        return self::forTeam($team)->pluck('name', 'id');
    }

    public static function includes(User $user, Team $team): bool
    {
        return self::forTeam($team)->contains(
            fn (User $member): bool => (int) $member->id === (int) $user->id,
        );
    }

    /**
     * Prefer the user's current team when they are assignable staff there;
     * otherwise switch to the first allTeams() membership that qualifies.
     */
    public static function playableTeamFor(User $user): ?Team
    {
        $current = $user->currentTeam;
        if ($current instanceof Team && self::includes($user, $current))
        {
            return $current;
        }

        foreach ($user->allTeams() as $team)
        {
            if (! self::includes($user, $team))
            {
                continue;
            }

            $user->switchTeam($team);

            return $team;
        }

        return null;
    }
}
