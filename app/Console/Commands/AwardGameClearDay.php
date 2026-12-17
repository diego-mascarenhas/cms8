<?php

namespace App\Console\Commands;

use App\Models\GameExperience;
use App\Models\Task;
use App\Models\Team;
use App\Models\Ticket;
use App\Services\GameExperienceService;
use App\Support\AssignableTeamUsers;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class AwardGameClearDay extends Command
{
    protected $signature = 'game:award-clear-day';

    protected $description = 'Reward active game staff with no outstanding assigned tasks or tickets';

    public function handle(GameExperienceService $experience): int
    {
        $now = now();
        $activity = GameExperience::query()
            ->whereBetween('created_at', [$now->copy()->startOfDay(), $now])
            ->whereNotIn('action', ['clear_day', 'positive_rating'])
            ->where('xp', '>', 0);

        $teams = Team::query()->whereIn('id', (clone $activity)->select('team_id'))
            ->with(['owner', 'users'])->lazyById();

        foreach ($teams as $team)
        {
            $eligible = (clone $activity)->where('team_id', $team->id)
                ->whereIn('user_id', AssignableTeamUsers::forTeam($team)->pluck('id'))
                ->whereNotExists(Task::query()->where('team_id', $team->id)
                    ->whereColumn('responsible_id', 'game_experiences.user_id')
                    ->whereDoesntHave('status', fn (Builder $status): Builder => $status->where('name', 'DONE')))
                ->whereNotExists(Ticket::query()->where('team_id', $team->id)
                    ->whereColumn('assigned_to', 'game_experiences.user_id')
                    ->where('status', '!=', 'closed'))
                ->distinct()->pluck('user_id');

            foreach ($eligible as $userId)
            {
                $experience->award($team->id, $userId, 'clear_day', 'date:'.$now->toDateString(), $now);
            }
        }

        return self::SUCCESS;
    }
}
