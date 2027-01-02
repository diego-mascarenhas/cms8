<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Team;
use App\Models\User;

trait ResolvesKnowledgeActor
{
    /**
     * @return array{0: ?User, 1: ?int}
     */
    protected function actor(): array
    {
        $user = auth()->user();
        if (! $user instanceof User)
        {
            return [null, null];
        }

        $teamId = (int) ($user->current_team_id ?: $user->currentTeam?->id);
        if ($teamId <= 0)
        {
            $owned = $user->ownedTeams()->first();
            $teamId = $owned instanceof Team ? (int) $owned->id : 0;
        }

        if ($teamId <= 0)
        {
            return [$user, null];
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if ($team instanceof Team)
        {
            $user->setRelation('currentTeam', $team);
        }

        return [$user, $teamId];
    }
}
