<?php

namespace Tests\Feature\Api;

use App\Models\GameExperience;
use App\Models\User;
use App\Services\GameExperienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GameExperienceTest extends TestCase
{
    use RefreshDatabase;

    private function player(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();

        return $user;
    }

    public function test_unique_awards_and_fast_reply_boundaries(): void
    {
        $this->freezeSecond();
        $player = $this->player();
        $team = $player->currentTeam;
        $member = User::factory()->create();
        $team->users()->attach($member, ['role' => 'employee']);
        $other = $this->player();
        $service = app(GameExperienceService::class);
        $service->award($team->id, $player->id, 'whatsapp_reply', 'whatsapp:1', now()->subSeconds(299));
        $service->award($team->id, $player->id, 'whatsapp_reply', 'whatsapp:1');
        $service->award($team->id, $member->id, 'whatsapp_reply', 'whatsapp:1');
        $service->award($team->id, $other->id, 'email_reply', 'email:2');
        $service->award($other->current_team_id, $other->id, 'whatsapp_reply', 'whatsapp:1');
        $service->award($team->id, $player->id, 'email_reply', 'email:1', now()->subMinutes(5));
        $service->award($team->id, $player->id, 'ticket_reply', 'ticket:1', now()->addSecond());
        $service->award($team->id, $player->id, 'email_archive', 'email:1', now());
        $service->award($team->id, $player->id, 'unknown', 'ticket:1');
        $service->award($team->id, $player->id, 'clear_day', 'date:today');
        $service->award($team->id, $member->id, 'clear_day', 'date:today');

        $this->assertDatabaseCount('game_experiences', 7);
        $this->assertSame(82, (int) GameExperience::query()->where('user_id', $player->id)->sum('xp'));
        $this->assertDatabaseHas('game_experiences', ['user_id' => $member->id, 'xp' => 50]);
        $this->assertSame(4020, $service->todayEnergySeconds($team->id, $player->id));
        $progress = $service->todayProgress($team->id, $player->id);
        $this->assertSame(82, $progress['xp']);
        $this->assertSame(5, $progress['actions']);
        $this->assertArrayHasKey('email_reply', $progress['byAction']);
    }

    public function test_productive_actions_award_energy_bonuses(): void
    {
        $player = $this->player();
        $team = $player->currentTeam;
        $service = app(GameExperienceService::class);
        $service->award($team->id, $player->id, 'lead_created', 'contact:1');
        $service->award($team->id, $player->id, 'task_completed', 'task:1');
        $service->award($team->id, $player->id, 'budget_created', 'project:1');
        $service->award($team->id, $player->id, 'client_advisor', 'contact:2');
        $service->award($team->id, $player->id, 'project_responsible', 'project:2');

        $this->assertSame(4500, $service->todayEnergySeconds($team->id, $player->id));
        $this->assertSame(75, (int) GameExperience::query()->where('user_id', $player->id)->sum('xp'));
    }

    public function test_history_is_personal_and_rankings_count_only_the_current_period(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16)->startOfDay());
        $owner = $this->player();
        $team = $owner->currentTeam;
        $member = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($member, ['role' => 'employee']);
        $service = app(GameExperienceService::class);
        $this->travelTo(now()->subDays(10), function () use ($service, $team, $owner): void
        {
            $service->award($team->id, $owner->id, 'ticket_resolved', 'ticket:99');
        });
        $this->travelTo(now()->setDate(2026, 12, 16)->startOfDay());
        foreach (range(1, 16) as $id)
        {
            $service->award($team->id, $member->id, 'email_reply', "email:{$id}");
        }
        $service->award($team->id, $member->id, 'ticket_reply', 'ticket:1', now());
        $this->withToken($member->createToken('game-test')->plainTextToken);
        $url = "/api/growhit-game/experience?teamId={$team->id}&userId={$member->id}";
        $this->getJson($url)->assertOk()->assertJsonPath('xp', 175)->assertJsonPath('level', 2)
            ->assertJsonCount(1, 'weekly')->assertJsonPath('weekly.0.userId', $member->id)
            ->assertJsonPath('monthly.1.xp', 25)->assertJsonCount(2, 'medals')
            ->assertJsonCount(15, 'history')->assertJsonPath('history.0.xp', 15)
            ->assertJsonPath('pages', 2);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(2, 'history')->assertJsonMissing(['subject' => 'ticket:99']);
        $this->getJson($url.'&page=0')->assertUnprocessable();
        $this->getJson("/api/growhit-game/experience?teamId={$team->id}&userId={$owner->id}")->assertConflict();
    }

    public function test_guests_and_clients_cannot_read_or_earn_experience(): void
    {
        $this->getJson('/api/growhit-game/experience')->assertUnauthorized();
        $team = $this->player()->currentTeam;
        $client = User::factory()->create(['current_team_id' => $team->id]);
        $team->users()->attach($client, ['role' => 'client']);
        $this->withToken($client->createToken('game-test')->plainTextToken);
        $this->getJson("/api/growhit-game/experience?teamId={$team->id}&userId={$client->id}")->assertForbidden();
        app(GameExperienceService::class)->award($team->id, $client->id, 'assignment', 'ticket:1');

        $this->assertDatabaseCount('game_experiences', 0);
    }
}
