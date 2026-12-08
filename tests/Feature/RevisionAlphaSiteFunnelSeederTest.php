<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\RevisionAlphaSiteFunnelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RevisionAlphaSiteFunnelSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_a_visible_funnel_and_email_action_for_revision_alpha(): void
    {
        $user = $this->revisionAlphaAdmin();

        $this->seed(RevisionAlphaSiteFunnelSeeder::class);

        $funnel = Automation::withoutGlobalScope('team')
            ->where('team_id', $user->current_team_id)
            ->where('slug', RevisionAlphaSiteFunnelSeeder::FUNNEL_SLUG)
            ->first();
        $action = Automation::withoutGlobalScope('team')
            ->where('team_id', $user->current_team_id)
            ->where('slug', RevisionAlphaSiteFunnelSeeder::EMAIL_ACTION_SLUG)
            ->first();

        $this->assertNotNull($funnel);
        $this->assertTrue($funnel->isFunnel());
        $this->assertSame('Revision Alpha', $funnel->name);
        $this->assertSame(6, $funnel->steps()->count());
        $this->assertNotNull($action);
        $this->assertTrue($action->isAction());
        $this->assertTrue(
            $funnel->transitions()->where('to_automation_id', $action->id)->exists(),
        );

        $this->actingAs($user)
            ->get(route('funnel.flow', $funnel))
            ->assertOk()
            ->assertSee('Facturas y pagos', false)
            ->assertSee('Hosting y correos', false)
            ->assertSee('Enviar resumen por email', false);
    }

    private function revisionAlphaAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create([
            'user_id' => $user->id,
            'name' => "REVISION ALPHA's Team",
        ]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole($role);
        $this->enableTeamModules($team, ['automations']);

        return $user->refresh();
    }
}
