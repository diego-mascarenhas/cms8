<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantBoardTest extends TestCase
{
    use RefreshDatabase;

    public function test_map_shows_the_public_door_and_estimator_prompts(): void
    {
        $user = $this->createUserWithTeamAndRole();
        $projects = Module::query()->create([
            'key' => 'projects',
            'name' => 'Projects',
            'description' => 'Projects',
            'is_core' => false,
            'status' => 1,
            'order' => 0,
        ]);
        $products = Module::query()->create([
            'key' => 'products',
            'name' => 'Products',
            'description' => 'Products',
            'is_core' => false,
            'status' => 1,
            'order' => 1,
        ]);

        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $user->current_team_id,
            'module_id' => $projects->id,
            'section_key' => 'budget_chat',
            'section_label' => 'Presupuesto: chat de necesidad (funnel)',
            'prompt_instruction' => 'chat',
            'is_active' => true,
            'order' => 1,
        ]);
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $user->current_team_id,
            'module_id' => $products->id,
            'section_key' => 'wapify_me',
            'section_label' => 'Wapify.Me',
            'prompt_instruction' => 'marca',
            'is_active' => true,
            'order' => 2,
        ]);

        $this->actingAs($user)
            ->get(route('prompt.map'))
            ->assertOk()
            ->assertSee('POST /api/embed/automation/{token}/assistant', false)
            ->assertSee('projects:budget_chat', false)
            ->assertSee('projects:budget_spec', false)
            ->assertSee('Wapify.Me', false)
            ->assertDontSee('retire_own_brand_prompts.sql', false);
    }

    private function createUserWithTeamAndRole(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole($role);
        $this->enableTeamModules($team, ['prompts']);

        return $user->refresh();
    }
}
