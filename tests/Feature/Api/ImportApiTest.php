<?php

namespace Tests\Feature\Api;

use App\Enums\InvoiceSourceProvider;
use App\Models\Enterprise;
use App\Models\ImportCredential;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Team;
use App\Models\User;
use App\Services\Import\ImportCredentialService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ImportApiTest extends TestCase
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

    /**
     * @return array{0: Team, 1: string, 2: ImportCredential}
     */
    private function teamWithImportToken(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $created = app(ImportCredentialService::class)->create($team, 'Importer');

        return [$team, $created['plain'], $created['credential']];
    }

    /**
     * @return array<string, mixed>
     */
    private function companyPayload(array $overrides = []): array
    {
        return array_merge([
            'source_reference_id' => 'co-100',
            'name' => 'Acme SA',
            'type_id' => 1,
            'status_id' => 2,
            'email' => 'billing@acme.test',
            'billing_name' => 'Acme SA',
            'identification_number' => '30-11111111-1',
            'tax_status_type_id' => 1,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(array $overrides = []): array
    {
        return array_merge([
            'source_reference_id' => 'inv-900',
            'enterprise_source_reference_id' => 'co-100',
            'number' => '0001-00000001',
            'type_id' => 1,
            'operation' => 'sell',
            'date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 121,
            'balance' => 121,
            'status' => 1,
            'currency' => 'ARS',
            'items' => [
                [
                    'description' => 'Service',
                    'quantity' => 1,
                    'unit_price' => 100,
                    'tax_percentage' => 21,
                ],
            ],
        ], $overrides);
    }

    public function test_unauthenticated_import_is_rejected(): void
    {
        $this->postJson('/api/import/enterprises', [
            'records' => [$this->companyPayload()],
        ])->assertUnauthorized();
    }

    public function test_team_api_token_can_import_companies_and_invoices(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $token = $team->createApiToken('communications', '*')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload(['team_id' => $team->id + 99])],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $enterprise = Enterprise::withoutGlobalScopes()
            ->where('source_reference_id', 'co-100')
            ->first();

        $this->assertNotNull($enterprise);
        $this->assertSame($team->id, $enterprise->team_id);
        $this->assertSame(InvoiceSourceProvider::IdoneoImport->value, $enterprise->source_provider);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [$this->invoicePayload()],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'inv-900')
            ->first();

        $this->assertNotNull($invoice);
        $this->assertSame(InvoiceSourceProvider::IdoneoImport->value, $invoice->source_provider);
        $this->assertSame($enterprise->id, $invoice->enterprise_id);
    }

    public function test_revoked_team_api_token_cannot_import(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $created = $team->createApiToken('communications', '*');

        $this->assertTrue($team->revokeApiTokenById($created['token']['id']));

        $this->withHeader('Authorization', 'Bearer '.$created['plain'])
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload()],
            ])
            ->assertUnauthorized();
    }

    public function test_team_api_token_import_stays_on_token_team(): void
    {
        $userA = User::factory()->withPersonalTeam()->create();
        $teamA = $userA->ownedTeams()->firstOrFail();
        $tokenA = $teamA->createApiToken('communications', '*')['plain'];

        $userB = User::factory()->withPersonalTeam()->create();
        $teamB = $userB->ownedTeams()->firstOrFail();
        $tokenB = $teamB->createApiToken('communications', '*')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk()
            ->assertJsonPath('failed', 1);

        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('team_id', $teamB->id)->count());
        $this->assertSame(1, Enterprise::withoutGlobalScopes()->where('team_id', $teamA->id)->count());
    }

    public function test_sanctum_token_cannot_call_import_endpoints(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/import/enterprises', [
            'records' => [$this->companyPayload()],
        ])->assertUnauthorized();
    }

    public function test_import_token_cannot_call_other_api_routes(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/enterprises')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/team/communications')
            ->assertUnauthorized();
    }

    public function test_revoked_import_token_is_rejected(): void
    {
        [, $token, $credential] = $this->teamWithImportToken();
        app(ImportCredentialService::class)->revoke($credential);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload()],
            ])
            ->assertUnauthorized();
    }

    public function test_imports_and_updates_companies_from_source_id(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload()],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('results.0.status', 'created');

        $this->assertDatabaseHas('enterprises', [
            'team_id' => $team->id,
            'source_provider' => InvoiceSourceProvider::IdoneoImport->value,
            'source_reference_id' => 'co-100',
            'name' => 'Acme SA',
            'status_id' => 2,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload(['name' => 'Acme Updated'])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('results.0.status', 'updated');

        $this->assertSame(1, Enterprise::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertDatabaseHas('enterprises', [
            'team_id' => $team->id,
            'source_reference_id' => 'co-100',
            'name' => 'Acme Updated',
        ]);
        $this->assertDatabaseHas('enterprise_billing_addresses', [
            'identification_number' => '30-11111111-1',
        ]);
    }

    public function test_company_import_keeps_fiscal_fields_when_only_billing_name_is_sent(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload(['tax_status_type_id' => 2])],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [[
                    'source_reference_id' => 'co-100',
                    'name' => 'Acme SA',
                    'type_id' => 1,
                    'status_id' => 2,
                    'billing_name' => 'Acme Billing',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('failed', 0);

        $enterprise = Enterprise::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'co-100')
            ->firstOrFail();

        $this->assertDatabaseHas('enterprise_billing_addresses', [
            'enterprise_id' => $enterprise->id,
            'name' => 'Acme Billing',
            'identification_number' => '30-11111111-1',
            'tax_status_type_id' => 2,
        ]);
    }

    public function test_company_import_ignores_team_and_provider_from_the_body(): void
    {
        [$team, $token] = $this->teamWithImportToken();
        $otherTeam = Team::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'team_id' => $otherTeam->id,
                'source_provider' => 'stripe',
                'records' => [$this->companyPayload([
                    'team_id' => $otherTeam->id,
                    'source_provider' => 'manual',
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertDatabaseHas('enterprises', [
            'team_id' => $team->id,
            'source_provider' => InvoiceSourceProvider::IdoneoImport->value,
            'source_reference_id' => 'co-100',
        ]);
        $this->assertDatabaseMissing('enterprises', [
            'team_id' => $otherTeam->id,
            'source_reference_id' => 'co-100',
        ]);
    }

    public function test_same_company_source_id_can_exist_on_two_teams(): void
    {
        [$teamA, $tokenA] = $this->teamWithImportToken();
        [$teamB, $tokenB] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload(['name' => 'Other Team Co'])]])
            ->assertOk();

        $this->assertSame(1, Enterprise::withoutGlobalScopes()->where('team_id', $teamA->id)->where('source_reference_id', 'co-100')->count());
        $this->assertSame(1, Enterprise::withoutGlobalScopes()->where('team_id', $teamB->id)->where('source_reference_id', 'co-100')->count());
    }

    public function test_company_batch_returns_per_record_results(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [
                    $this->companyPayload(),
                    $this->companyPayload(['source_reference_id' => 'co-bad', 'name' => '']),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('results.1.status', 'failed');
    }

    public function test_imports_and_updates_invoices_by_source_id_not_number(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'inv-900')
            ->first();

        $this->assertNotNull($invoice);
        $this->assertSame(InvoiceSourceProvider::IdoneoImport->value, $invoice->source_provider);
        $this->assertSame('0001-00000001', $invoice->number);
        $this->assertSame(1, InvoiceItem::query()->where('invoice_id', $invoice->id)->count());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [$this->invoicePayload([
                    'number' => '0001-00000999',
                    'balance' => 0,
                    'status' => 2,
                    'items' => [
                        [
                            'description' => 'Updated service',
                            'quantity' => 2,
                            'unit_price' => 50,
                            'tax_percentage' => 21,
                        ],
                    ],
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $invoice->refresh();
        $this->assertSame('0001-00000999', $invoice->number);
        $this->assertEquals(0, (float) $invoice->balance);
        $this->assertSame('Updated service', InvoiceItem::query()->where('invoice_id', $invoice->id)->value('description'));
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('team_id', $team->id)->count());
    }

    public function test_invoice_headers_without_lines_are_accepted(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $header = $this->invoicePayload();
        unset($header['items']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', ['records' => [$header]])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('failed', 0);

        $invoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'inv-900')
            ->first();

        $this->assertNotNull($invoice);
        $this->assertEquals(121, (float) $invoice->total_amount);
        $this->assertSame(0, InvoiceItem::query()->where('invoice_id', $invoice->id)->count());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [$this->invoicePayload(['balance' => 0, 'status' => 2])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $this->assertSame(1, InvoiceItem::query()->where('invoice_id', $invoice->id)->count());

        $headerAgain = $this->invoicePayload(['balance' => 10, 'items' => null]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', ['records' => [$headerAgain]])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $invoice->refresh();
        $this->assertEquals(10, (float) $invoice->balance);
        $this->assertSame(1, InvoiceItem::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame('Service', InvoiceItem::query()->where('invoice_id', $invoice->id)->value('description'));
    }

    public function test_invoice_import_does_not_use_invoice_number_as_unique_key(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [
                    $this->invoicePayload(['source_reference_id' => 'inv-1', 'number' => 'SHARED']),
                    $this->invoicePayload(['source_reference_id' => 'inv-2', 'number' => 'SHARED']),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('created', 2);

        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('team_id', $team->id)->where('number', 'SHARED')->count());
    }

    public function test_same_invoice_source_id_can_exist_on_two_teams(): void
    {
        [$teamA, $tokenA] = $this->teamWithImportToken();
        [$teamB, $tokenB] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk()
            ->assertJsonPath('created', 1);
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('team_id', $teamA->id)->where('source_reference_id', 'inv-900')->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('team_id', $teamB->id)->where('source_reference_id', 'inv-900')->count());
    }

    public function test_invoice_for_another_teams_company_is_rejected(): void
    {
        [, $tokenA] = $this->teamWithImportToken();
        [$teamB, $tokenB] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk()
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('results.0.status', 'failed');

        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('team_id', $teamB->id)->count());
    }

    public function test_soft_deleted_invoice_is_restored_on_upsert(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', ['records' => [$this->invoicePayload()]])
            ->assertOk();

        $invoice = Invoice::withoutGlobalScopes()->where('source_reference_id', 'inv-900')->firstOrFail();
        $invoice->delete();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [$this->invoicePayload(['balance' => 10])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $invoice->refresh();
        $this->assertFalse($invoice->trashed());
        $this->assertEquals(10, (float) $invoice->balance);
        $this->assertSame($team->id, $invoice->team_id);
    }

    public function test_credit_note_prefix_is_rejected(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/invoices', [
                'records' => [$this->invoicePayload(['source_reference_id' => 'cn_123'])],
            ])
            ->assertOk()
            ->assertJsonPath('failed', 1);
    }
}
