<?php

namespace Tests\Feature;

use App\Enums\ContactInteractionType;
use App\Models\Automation;
use App\Models\AutomationFlowSession;
use App\Models\AutomationStep;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\ContactStatus;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OperationsActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_lists_channel_messages_and_funnel_steps(): void
    {
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);
        $user = $this->createUserWithTeam();
        $contact = Contact::withoutGlobalScope('team')->create([
            'team_id' => $user->current_team_id,
            'name' => 'Ana',
            'surname' => 'Cliente',
            'email' => 'ana@example.test',
            'language' => 'es',
            'country' => 724,
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
            'status_id' => ContactStatus::query()->where('name', 'Cliente')->value('id'),
        ]);
        ContactInteraction::query()->create([
            'contact_id' => $contact->id,
            'user_id' => $user->id,
            'type' => ContactInteractionType::WhatsApp,
            'subject' => 'Recordatorio de factura',
            'body' => 'Te escribo por WhatsApp.',
            'occurred_at' => now(),
        ]);

        $funnel = Automation::factory()->funnel()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Revision Alpha',
        ]);
        $step = AutomationStep::factory()->create([
            'automation_id' => $funnel->id,
            'label' => 'Facturas y pagos',
            'is_entry' => true,
        ]);
        AutomationFlowSession::query()->create([
            'team_id' => $user->current_team_id,
            'automation_id' => $funnel->id,
            'channel' => 'api',
            'external_key' => 'browser-anon',
            'current_step_id' => $step->id,
            'meta' => [],
            'last_message_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('activity.index'))
            ->assertOk()
            ->assertSee('Ana Cliente', false)
            ->assertSee('WhatsApp', false)
            ->assertSee('Recordatorio de factura', false)
            ->assertSee($user->name, false)
            ->assertSee('Sin identificar', false)
            ->assertSee('Facturas y pagos', false);
    }

    private function createUserWithTeam(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['guard_name' => 'web']);
        $user = User::factory()->create(['name' => 'Marta Equipo']);
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole($role);

        return $user->refresh();
    }
}
