<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use App\Services\GrowhitVisionAssistantService;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamSettingsVisionAssistantTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Team}
     */
    private function actingTeamAdmin(): array
    {
        $this->seed(ModuleSeeder::class);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user, $team];
    }

    public function test_chat_settings_shows_the_vision_assistant_card(): void
    {
        [$user, $team] = $this->actingTeamAdmin();

        $this->actingAs($user)
            ->get(route('team-settings.edit', ['team' => $team, 'group' => 'chat']))
            ->assertOk()
            ->assertSee('vision_assistant_prompt_key', false)
            ->assertSee('vision_assistant_funnel_id', false);
    }

    public function test_owner_can_assign_the_vision_entry_prompt_and_funnel(): void
    {
        [$user, $team] = $this->actingTeamAdmin();
        $module = Module::query()->where('key', 'chat')->firstOrFail();
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'vision_entrada',
            'section_label' => 'Visión',
            'prompt_instruction' => 'Recibí a la persona en la sala de visión.',
            'is_active' => true,
            'order' => 0,
        ]);
        $funnel = Automation::factory()->funnel()->withChannels(['vision' => true])->create(['team_id' => $team->id]);
        $blocked = Automation::factory()->funnel()->create(['team_id' => $team->id, 'name' => 'Embudo sin visión']);

        $this->actingAs($user)
            ->get(route('team-settings.edit', ['team' => $team, 'group' => 'chat']))
            ->assertOk()
            ->assertSee($funnel->name, false)
            ->assertDontSee('Embudo sin visión', false);

        $this->actingAs($user)
            ->post(route('team-settings.chat.vision-assistant', $team), [
                'prompt_key' => 'chat:vision_entrada',
                'funnel_id' => $blocked->id,
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->post(route('team-settings.chat.vision-assistant', $team), [
                'prompt_key' => 'chat:vision_entrada',
                'funnel_id' => $funnel->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $team->refresh();
        $this->assertSame('chat:vision_entrada', $team->getSetting(GrowhitVisionAssistantService::PROMPT_SETTING));
        $this->assertSame((string) $funnel->id, (string) $team->getSetting(GrowhitVisionAssistantService::FUNNEL_SETTING));
    }
}
