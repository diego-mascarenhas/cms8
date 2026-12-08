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
            ->assertSee('id="activity-table"', false)
            ->assertSee('datatables-bootstrap5.js', false);

        $response = $this->actingAs($user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->activityDataTableUrl(''));

        $response->assertOk();
        $this->assertSame(2, (int) $response->json('recordsTotal'));
        $body = json_encode($response->json('data'));
        $this->assertStringContainsString('Ana Cliente', (string) $body);
        $this->assertStringContainsString('WhatsApp', (string) $body);
        $this->assertStringContainsString('Recordatorio de factura', (string) $body);
        $this->assertStringContainsString($user->name, (string) $body);
        $this->assertStringContainsString('Sin identificar', (string) $body);
        $this->assertStringContainsString('Facturas y pagos', (string) $body);

        $filtered = $this->actingAs($user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->activityDataTableUrl('Facturas'));

        $filtered->assertOk();
        $this->assertSame(1, (int) $filtered->json('recordsFiltered'));
        $this->assertStringContainsString('Facturas y pagos', (string) json_encode($filtered->json('data')));
    }

    private function activityDataTableUrl(string $searchValue): string
    {
        $columnKeys = ['occurred_at', 'occurred_label', 'person', 'channel', 'detail', 'actor'];
        $columns = [];
        foreach ($columnKeys as $data)
        {
            $columns[] = [
                'data' => $data,
                'name' => $data,
                'searchable' => $data === 'occurred_at' ? 'false' : 'true',
                'orderable' => 'true',
                'search' => ['value' => '', 'regex' => 'false'],
            ];
        }

        return route('activity.index').'?'.http_build_query([
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => $searchValue, 'regex' => 'false'],
            'order' => [['column' => 0, 'dir' => 'desc']],
            'columns' => $columns,
        ]);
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
