<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Team-wide records (calendar, mailbox) stay hidden while the viewer is a client member.
 * Queries that never call a policy still pass through this scope.
 */
class HideFromActingTeamClients implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        if ($user && $user->actsAsClientOnTeam($user->currentTeam))
        {
            $builder->whereRaw('1 = 0');
        }
    }
}
