<?php

namespace Tests\Feature\Api;

use App\Enums\InvoiceSourceProvider;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Import\ImportCredentialService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamInvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            EnterpriseTaxStatusTypeSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
    }

    public function test_unauthenticated_team_invoice_list_is_rejected(): void
    {
        $this->getJson('/api/team/invoices')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Token not provided');
    }

    public function test_team_token_lists_imported_invoices_and_companies(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $token = $team->createApiToken('communications', '*')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [[
                    'source_reference_id' => 'co-100',
                    'name' => 'Acme SA',
                    'type_id' => 1,
                    'status_id' => 2,
                ]],
            ])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [[
                    'source_reference_id' => 'inv-900',
                    'enterprise_source_reference_id' => 'co-100',
                    'number' => '0001-00000001',
                    'type_id' => 1,
                    'operation' => 'sell',
                    'date' => '2026-12-01',
                    'gross_amount' => 100,
                    'total_amount' => 121,
                    'balance' => 121,
                    'status' => 1,
                    'currency' => 'ARS',
                ]],
            ])
            ->assertOk();

        $invoice = Invoice::withoutGlobalScopes()->where('source_reference_id', 'inv-900')->firstOrFail();
        $enterprise = Enterprise::withoutGlobalScopes()->where('source_reference_id', 'co-100')->firstOrFail();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/team/invoices')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('team.id', $team->id)
            ->assertJsonPath('data.data.0.id', $invoice->id)
            ->assertJsonPath('data.data.0.source_provider', InvoiceSourceProvider::IdoneoImport->value)
            ->assertJsonPath('data.data.0.source_reference_id', 'inv-900')
            ->assertJsonPath('data.data.0.number', '0001-00000001')
            ->assertJsonPath('data.data.0.enterprise.id', $enterprise->id)
            ->assertJsonPath('data.data.0.enterprise.name', 'Acme SA')
            ->assertJsonPath('data.data.0.gross_amount', 100)
            ->assertJsonPath('data.data.0.total_amount', 121)
            ->assertJsonPath('data.data.0.balance', 121)
            ->assertJsonPath('data.data.0.currency', 'ARS')
            ->assertJsonPath('data.data.0.date', '2026-12-01')
            ->assertJsonPath('data.data.0.status', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/team/enterprises')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $enterprise->id)
            ->assertJsonPath('data.data.0.source_provider', InvoiceSourceProvider::IdoneoImport->value)
            ->assertJsonPath('data.data.0.source_reference_id', 'co-100');
    }

    public function test_team_token_does_not_list_another_teams_invoices(): void
    {
        $userA = User::factory()->withPersonalTeam()->create();
        $teamA = $userA->ownedTeams()->firstOrFail();
        $tokenA = $teamA->createApiToken('communications', '*')['plain'];

        $userB = User::factory()->withPersonalTeam()->create();
        $teamB = $userB->ownedTeams()->firstOrFail();
        $tokenB = $teamB->createApiToken('communications', '*')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', [
                'records' => [[
                    'source_reference_id' => 'co-100',
                    'name' => 'Acme SA',
                    'type_id' => 1,
                    'status_id' => 2,
                ]],
            ])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/invoices', [
                'records' => [[
                    'source_reference_id' => 'inv-900',
                    'enterprise_source_reference_id' => 'co-100',
                    'number' => '0001-00000001',
                    'type_id' => 1,
                    'operation' => 'sell',
                    'date' => '2026-12-01',
                    'gross_amount' => 100,
                    'total_amount' => 121,
                    'balance' => 121,
                    'status' => 1,
                    'currency' => 'ARS',
                ]],
            ])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson('/api/team/invoices')
            ->assertOk()
            ->assertJsonPath('team.id', $teamB->id)
            ->assertJsonPath('data.total', 0);
    }

    public function test_import_credential_cannot_list_team_invoices(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $token = app(ImportCredentialService::class)->create($team, 'Importer')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/team/invoices')
            ->assertUnauthorized();
    }

    public function test_revoked_team_token_cannot_list_invoices(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $created = $team->createApiToken('communications', '*');
        $team->revokeApiTokenById($created['token']['id']);

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->getJson('/api/team/invoices')
            ->assertUnauthorized();
    }
}
