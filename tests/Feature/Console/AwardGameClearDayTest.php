<?php

namespace Tests\Feature\Console;

use App\Models\GameExperience;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AwardGameClearDayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-16 23:59:00'));
    }

    public function test_command_is_due_at_the_end_of_the_day(): void
    {
        $bonus = collect(app(Schedule::class)->events())
            ->sole(fn ($event): bool => str_contains((string) $event->command, 'game:award-clear-day'));
        $this->assertTrue($bonus->isDue($this->app));
        $this->travelTo(Carbon::parse('2026-12-16 23:58:00'));
        $this->assertFalse($bonus->isDue($this->app));
    }

    public function test_only_active_current_staff_are_rewarded_once_each(): void
    {
        $team = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
        $employee = $this->member($team);
        $this->activity($team, $team->owner, now()->startOfDay());
        $this->activity($team, $team->owner, now());
        $this->activity($team, $employee, now());
        $this->activity($team, $this->member($team), now()->startOfDay()->subSecond());
        $this->activity($team, $this->member($team, 'client'), now());
        $this->activity($team, User::factory()->create(), now());
        $this->activity($team, $this->member($team), now(), 'clear_day');
        $this->activity($team, $this->member($team), now(), 'positive_rating');
        $this->member($team);

        $this->artisan('game:award-clear-day')->assertSuccessful();
        $this->artisan('game:award-clear-day')->assertSuccessful();
        $bonuses = GameExperience::query()->where('action', 'clear_day')->where('subject', 'like', '%date:2026-12-16')->get();
        $this->assertEqualsCanonicalizing([$team->user_id, $employee->id], $bonuses->pluck('user_id')->all());
    }

    public function test_only_unfinished_work_assigned_in_the_same_team_blocks_the_bonus(): void
    {
        $this->seed(TaskStatusSeeder::class);
        $owner = User::factory()->withPersonalTeam()->create();
        $team = $owner->ownedTeams()->firstOrFail();
        $other = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
        $reviewer = $this->member($team);
        $agent = $this->member($team);
        foreach ([$owner, $reviewer, $agent] as $user)
        {
            $this->activity($team, $user, now());
        }

        $fields = ['title' => 'Review', 'start_date' => today(), 'due_date' => today()->addDay(), 'order' => 1];
        $pending = TaskStatus::query()->where('name', 'REVIEW')->firstOrFail()->id;
        $done = TaskStatus::query()->where('name', 'DONE')->firstOrFail()->id;
        Task::query()->create($fields + ['team_id' => $team->id, 'responsible_id' => $reviewer->id, 'status_id' => $pending]);
        Task::query()->create($fields + ['team_id' => $team->id, 'responsible_id' => $owner->id, 'status_id' => $done]);
        Task::query()->create($fields + ['team_id' => $team->id, 'responsible_id' => $owner->id, 'status_id' => $pending])->delete();
        Task::query()->create($fields + ['team_id' => $other->id, 'responsible_id' => $owner->id, 'status_id' => $pending]);
        Ticket::factory()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'assigned_to' => $agent->id, 'status' => 'waiting_client']);
        Ticket::factory()->closed()->create(['team_id' => $team->id, 'user_id' => $owner->id, 'assigned_to' => $owner->id]);
        Ticket::factory()->open()->create(['team_id' => $other->id, 'user_id' => $owner->id, 'assigned_to' => $owner->id]);

        $this->artisan('game:award-clear-day')->assertSuccessful();
        $bonus = GameExperience::query()->where('action', 'clear_day')->sole();
        $this->assertSame($owner->id, $bonus->user_id);
        $this->assertSame($team->id, $bonus->team_id);
    }

    private function member(Team $team, string $role = 'employee'): User
    {
        $user = User::factory()->create();
        $team->users()->attach($user->id, ['role' => $role]);

        return $user;
    }

    private function activity(Team $team, User $user, Carbon $at, string $action = 'ticket_reply'): void
    {
        GameExperience::query()->forceCreate([
            'team_id' => $team->id, 'user_id' => $user->id, 'action' => $action,
            'subject' => 'ticket:'.$user->id.':'.$at->timestamp, 'xp' => 10, 'created_at' => $at,
        ]);
    }
}
