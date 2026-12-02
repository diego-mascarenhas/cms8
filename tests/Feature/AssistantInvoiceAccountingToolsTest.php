<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AssistantToolsService;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssistantInvoiceAccountingToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_get_invoice_summary_and_list_unpaid_for_team_and_client(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $toro = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Toro Logística',
            'code' => 'cus_TTC3qSWyJcyyL0',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        $other = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Other Co',
            'code' => 'OTH1',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $toro->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-TORO-1',
            'date' => now()->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(),
            'gross_amount' => 120,
            'discount' => 0,
            'total_amount' => 120,
            'balance' => 120,
            'status' => 1,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $other->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-OTH-1',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 80,
            'discount' => 0,
            'total_amount' => 80,
            'balance' => 80,
            'status' => 1,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $toro->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-TORO-PAID',
            'date' => now()->toDateString(),
            'due_date' => now()->subDays(1)->toDateString(),
            'gross_amount' => 50,
            'discount' => 0,
            'total_amount' => 50,
            'balance' => 0,
            'status' => 2,
        ]);

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $summary = $tools->execute('get_invoice_summary', []);
        $this->assertStringContainsString('Impagas: 2', $summary);
        $this->assertStringContainsString('Vencidas: 1', $summary);

        $teamUnpaid = $tools->execute('list_invoices', ['filter' => 'unpaid']);
        $this->assertStringContainsString('F-TORO-1', $teamUnpaid);
        $this->assertStringContainsString('F-OTH-1', $teamUnpaid);
        $this->assertStringNotContainsString('F-TORO-PAID', $teamUnpaid);

        $overdue = $tools->execute('list_invoices', ['filter' => 'overdue']);
        $this->assertStringContainsString('F-TORO-1', $overdue);
        $this->assertStringNotContainsString('F-OTH-1', $overdue);

        $client = $tools->execute('list_invoices', [
            'filter' => 'unpaid',
            'client_query' => 'Toro Logística',
        ]);
        $this->assertStringContainsString('Toro Logística', $client);
        $this->assertStringContainsString('F-TORO-1', $client);
        $this->assertStringNotContainsString('F-OTH-1', $client);

        $byCode = $tools->execute('list_invoices', [
            'filter' => 'unpaid',
            'client_query' => 'cus_TTC3qSWyJcyyL0',
        ]);
        $this->assertStringContainsString('F-TORO-1', $byCode);
    }

    public function test_list_invoices_filters_by_issue_date(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Date Filter Co',
            'code' => 'DF1',
            'type_id' => 1,
            'status_id' => 2,
        ]);

        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-YDAY',
            'date' => $yesterday,
            'due_date' => $yesterday,
            'gross_amount' => 30,
            'discount' => 0,
            'total_amount' => 30,
            'balance' => 0,
            'status' => 2,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-TODAY',
            'date' => $today,
            'due_date' => $today,
            'gross_amount' => 40,
            'discount' => 0,
            'total_amount' => 40,
            'balance' => 0,
            'status' => 2,
        ]);

        $this->actingAs($user);
        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $result = $tools->execute('list_invoices', [
            'issued_from' => $yesterday,
            'issued_to' => $yesterday,
        ]);

        $this->assertStringContainsString('F-YDAY', $result);
        $this->assertStringNotContainsString('F-TODAY', $result);
        $this->assertStringContainsString('issued on '.$yesterday, $result);
        $this->assertStringContainsString('filter: all', $result);
    }

    public function test_accounting_tools_are_registered(): void
    {
        $names = array_map(
            fn (array $def) => (string) $def['name'],
            app(AssistantToolsService::class)->getDefinitions(),
        );

        $this->assertContains('get_invoice_summary', $names);
        $this->assertContains('list_invoices', $names);
        $this->assertContains('list_services', $names);

        $listDef = collect(app(AssistantToolsService::class)->getDefinitions())
            ->firstWhere('name', 'list_invoices');
        $this->assertIsArray($listDef);
        $this->assertArrayHasKey('issued_from', $listDef['input_schema']['properties']);
        $this->assertArrayHasKey('issued_to', $listDef['input_schema']['properties']);

        $servicesDef = collect(app(AssistantToolsService::class)->getDefinitions())
            ->firstWhere('name', 'list_services');
        $this->assertIsArray($servicesDef);
        $this->assertArrayHasKey('created_from', $servicesDef['input_schema']['properties']);
        $this->assertArrayHasKey('created_to', $servicesDef['input_schema']['properties']);
    }
}
