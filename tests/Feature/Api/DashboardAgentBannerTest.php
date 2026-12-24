<?php

namespace Tests\Feature\Api;

use App\Models\Team;
use App\Models\User;
use App\Services\AgentConversationContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardAgentBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_dashboard_shows_agent_banner_before_repeated_interactions(): void
    {
        $user = $this->makeAdminUser();

        $this->actingAs($user);
        $this->persistUserMessages($user, 4);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('agent_banner.visible', true)
            ->assertJsonPath('agent_banner.interactions', 4)
            ->assertJsonPath('agent_banner.hide_after', 5);
    }

    public function test_crm_dashboard_hides_agent_banner_after_five_user_messages(): void
    {
        $user = $this->makeAdminUser();

        $this->actingAs($user);
        $this->persistUserMessages($user, 5);

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('agent_banner.visible', false)
            ->assertJsonPath('agent_banner.interactions', 5);
    }

    public function test_crm_dashboard_banner_ignores_messages_from_another_team(): void
    {
        $user = $this->makeAdminUser();
        $otherTeam = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($otherTeam->id, ['role' => 'admin']);

        $this->actingAs($user);
        $service = app(AgentConversationContextService::class);

        foreach (range(1, 5) as $index)
        {
            $service->persistMessages(
                $user->id,
                'Mensaje de otro equipo '.$index,
                'Respuesta',
                null,
                [],
                [],
                [],
                [],
                (int) $otherTeam->id,
            );
        }

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('agent_banner.visible', true)
            ->assertJsonPath('agent_banner.interactions', 0);
    }

    private function makeAdminUser(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }

    private function persistUserMessages(User $user, int $count): void
    {
        $service = app(AgentConversationContextService::class);
        $teamId = (int) $user->current_team_id;

        foreach (range(1, $count) as $index)
        {
            $service->persistMessages(
                $user->id,
                'Pedido al agente '.$index,
                'Listo',
                null,
                [],
                [],
                [],
                [],
                $teamId,
            );
        }
    }
}
