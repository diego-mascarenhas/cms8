<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientShowInvoiceStatusFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_client_show_replaces_invoice_badges_with_status_selector(): void
    {
        [$user, $client] = $this->makeClientWithInvoices();

        $response = $this->actingAs($user)->get(route('client.show', $client->id));

        $response->assertOk();
        $response->assertDontSee('Saldo pendiente:', false);
        $response->assertDontSee('bg-label-primary">2 registros', false);
        $response->assertSee('id="client-invoice-status-filter"', false);
        $response->assertSee('Estado de las facturas', false);
        $this->assertMatchesRegularExpression('/<option value="all"[^>]*>\s*Todos\s*<\/option>/', $response->getContent());
        $this->assertMatchesRegularExpression('/<option value="Vencida"[^>]*>\s*Vencida\s*<\/option>/', $response->getContent());
        $this->assertMatchesRegularExpression('/<option value="Borrador"[^>]*>\s*Borrador\s*<\/option>/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/<option value="Cobrada"[^>]*>\s*Cobrada\s*<\/option>/', $response->getContent());
        $response->assertSee('data-search="Vencida"', false);
        $response->assertSee('data-search="Borrador"', false);
        $response->assertSee('clientInvoicesDt.column(6).search', false);
        $response->assertSee("window.jQuery(invoicesStatusFilter).on('change', applyInvoiceStatusFilter);", false);
    }

    public function test_client_without_invoices_hides_the_status_selector(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Sin Facturas',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $response = $this->actingAs($user)->get(route('client.show', $client->id));

        $response->assertOk();
        $response->assertDontSee('id="client-invoice-status-filter"', false);
        $response->assertDontSee('Saldo pendiente:', false);
        $response->assertSee('Sin facturas', false);
    }

    /**
     * @return array{0: User, 1: Enterprise}
     */
    private function makeClientWithInvoices(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $client = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Filtro Estados',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-0200',
            'date' => '2026-01-05',
            'due_date' => now()->subDays(5)->toDateString(),
            'gross_amount' => 200,
            'discount' => 0,
            'total_amount' => 200,
            'balance' => 200,
            'status' => 2,
        ]);

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $client->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-0002',
            'date' => '2020-01-01',
            'due_date' => null,
            'gross_amount' => 10,
            'discount' => 0,
            'total_amount' => 10,
            'balance' => 0,
            'status' => 9,
        ]);

        return [$user, $client];
    }
}
