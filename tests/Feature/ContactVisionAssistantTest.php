<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Module;
use App\Models\Prompt;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactVisionAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_manager_can_assign_a_vision_prompt_and_funnel_to_a_contact(): void
    {
        $this->seed([ModuleSeeder::class, ContactStatusSeeder::class, CountrySeeder::class, LanguageSeeder::class]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $module = Module::query()->where('key', 'chat')->firstOrFail();
        Prompt::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'section_key' => 'vision_cliente',
            'section_label' => 'Cliente visión',
            'prompt_instruction' => 'Hablale como cliente.',
            'is_active' => true,
            'order' => 0,
        ]);
        $funnel = Automation::factory()->funnel()->withChannels(['vision' => true])->create(['team_id' => $team->id]);
        $contact = Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Diego',
            'email' => 'diego.vision@example.com',
            'status_id' => ContactStatus::query()->where('name', 'Cliente')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('contact.show', $contact->id))
            ->assertOk()
            ->assertSee('Asistente de visión', false)
            ->assertSee('contact_vision_prompt_key', false);

        $this->actingAs($user)
            ->post(route('contact.vision-assistant', $contact->id), [
                'prompt_key' => 'chat:vision_cliente',
                'funnel_id' => $funnel->id,
            ])
            ->assertRedirect(route('contact.show', $contact->id));

        $contact->refresh();
        $this->assertSame('chat:vision_cliente', $contact->visionAssistantPromptKey());
        $this->assertSame($funnel->id, $contact->visionFunnelId());
    }
}
