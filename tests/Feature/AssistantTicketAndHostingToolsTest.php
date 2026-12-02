<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssistantToolsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantTicketAndHostingToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        Module::query()->firstOrCreate(
            ['key' => 'tickets'],
            [
                'name' => 'Tickets',
                'icon' => 'ticket',
                'description' => 'Support tickets',
                'is_core' => false,
                'status' => 1,
            ],
        );
    }

    public function test_ticket_list_search_detail_status_and_assign(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $team->enableModule('tickets');

        $assignee = User::factory()->create();
        $assignee->teams()->attach($team->id, ['role' => 'editor']);

        $open = Ticket::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'subject' => 'Campaña no envía',
            'description' => 'La campaña de abril falló al enviar',
            'status' => 'open',
            'priority' => 'high',
        ]);
        Ticket::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'subject' => 'Otro tema',
            'description' => 'Consulta general',
            'status' => 'closed',
            'priority' => 'low',
            'closed_at' => now(),
        ]);

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $listed = $tools->execute('list_tickets', ['status' => 'open']);
        $this->assertStringContainsString('Campaña no envía', $listed);
        $this->assertStringNotContainsString('Otro tema', $listed);

        $search = $tools->execute('search_tickets', ['query' => 'abril']);
        $this->assertStringContainsString('Campaña no envía', $search);

        $detail = $tools->execute('get_ticket', ['ticket_id' => $open->id]);
        $this->assertStringContainsString('Campaña no envía', $detail);
        $this->assertStringContainsString('high', $detail);

        $assigned = $tools->execute('assign_ticket', [
            'ticket_id' => $open->id,
            'user_id' => $assignee->id,
        ]);
        $this->assertStringContainsString($assignee->name, $assigned);
        $this->assertSame($assignee->id, (int) $open->fresh()->assigned_to);

        $closed = $tools->execute('update_ticket_status', [
            'ticket_id' => $open->id,
            'status' => 'closed',
        ]);
        $this->assertStringContainsString('closed', $closed);
        $this->assertSame('closed', $open->fresh()->status);
    }

    public function test_hosting_and_ticket_tools_are_registered(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        foreach ([
            'list_client_hosting',
            'list_hosting_plans',
            'switch_client_hosting_plan',
            'list_tickets',
            'search_tickets',
            'get_ticket',
            'update_ticket_status',
            'assign_ticket',
            'list_services',
        ] as $tool)
        {
            $this->assertContains($tool, $names);
        }

        $listTickets = collect(app(AssistantToolsService::class)->getDefinitions())
            ->firstWhere('name', 'list_tickets');
        $this->assertIsArray($listTickets);
        $this->assertArrayHasKey('created_from', $listTickets['input_schema']['properties']);
        $this->assertArrayHasKey('created_to', $listTickets['input_schema']['properties']);
    }

    public function test_list_client_hosting_requires_lookup(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $out = $tools->execute('list_client_hosting', []);
        $this->assertStringContainsString('Indicá', $out);
    }
}
