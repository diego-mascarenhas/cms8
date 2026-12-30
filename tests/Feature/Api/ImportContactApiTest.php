<?php

namespace Tests\Feature\Api;

use App\Enums\InvoiceSourceProvider;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\ImportCredential;
use App\Models\Team;
use App\Models\User;
use App\Services\Import\ImportCredentialService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ImportContactApiTest extends TestCase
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
            ContactStatusSeeder::class,
            LanguageSeeder::class,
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
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function contactPayload(array $overrides = []): array
    {
        return array_merge([
            'source_reference_id' => 'ct-10',
            'enterprise_source_reference_id' => 'co-100',
            'name' => 'Ada Lovelace',
            'surname' => 'Byron',
            'email' => 'ada@acme.test',
            'phone' => '+34 600 111 222',
            'whatsapp' => '+34 600 111 222',
        ], $overrides);
    }

    public function test_unauthenticated_contact_import_is_rejected(): void
    {
        $this->postJson('/api/import/contacts', [
            'records' => [$this->contactPayload()],
        ])->assertUnauthorized();
    }

    public function test_sanctum_token_cannot_import_contacts(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/import/contacts', [
            'records' => [$this->contactPayload()],
        ])->assertUnauthorized();
    }

    public function test_import_credential_upserts_contacts_by_source_id(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => [$this->contactPayload()]])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('results.0.status', 'created');

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'ct-10')
            ->first();

        $this->assertNotNull($contact);
        $this->assertSame(InvoiceSourceProvider::IdoneoImport->value, $contact->source_provider);
        $this->assertSame('Ada Lovelace', $contact->name);
        $this->assertSame('ada@acme.test', $contact->email);
        $this->assertSame(34600111222, (int) $contact->phone);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', [
                'records' => [$this->contactPayload(['name' => 'Ada Updated', 'email' => 'ada.updated@acme.test'])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $this->assertSame(1, Contact::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $contact->refresh();
        $this->assertSame('Ada Updated', $contact->name);
        $this->assertSame('ada.updated@acme.test', $contact->email);
    }

    public function test_team_api_token_can_import_contacts(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->firstOrFail();
        $token = $team->createApiToken('communications', '*')['plain'];

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [$this->companyPayload(['team_id' => $team->id + 99])],
            ])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', [
                'records' => [$this->contactPayload(['team_id' => $team->id + 99])],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $contact = Contact::withoutGlobalScopes()
            ->where('source_reference_id', 'ct-10')
            ->first();

        $this->assertNotNull($contact);
        $this->assertSame($team->id, $contact->team_id);
        $this->assertSame(InvoiceSourceProvider::IdoneoImport->value, $contact->source_provider);
    }

    public function test_contact_links_company_by_source_id_not_name(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', [
                'records' => [
                    $this->companyPayload(),
                    $this->companyPayload([
                        'source_reference_id' => 'co-200',
                        'name' => 'Other Co',
                    ]),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('created', 2);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', [
                'records' => [$this->contactPayload([
                    'enterprise_source_reference_id' => 'co-200',
                    'enterprise' => 'Acme SA',
                    'company_name' => 'Acme SA',
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'ct-10')
            ->firstOrFail();

        $linked = Enterprise::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'co-200')
            ->firstOrFail();

        $this->assertSame($linked->id, $contact->current_enterprise_id);
        $this->assertTrue($contact->enterprises()->where('enterprises.id', $linked->id)->exists());
        $this->assertFalse(
            $contact->enterprises()->where('enterprises.source_reference_id', 'co-100')->exists(),
        );
    }

    public function test_contact_is_not_linked_by_company_name_when_source_id_is_missing(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $payload = $this->contactPayload();
        unset($payload['enterprise_source_reference_id']);
        $payload['enterprise'] = 'Acme SA';

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => [$payload]])
            ->assertOk()
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('created', 0);

        $this->assertSame(0, Contact::withoutGlobalScopes()->count());
    }

    public function test_whatsapp_is_stored_on_phone_when_phone_is_omitted(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $payload = $this->contactPayload();
        unset($payload['phone']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => [$payload]])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $contact = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'ct-10')
            ->firstOrFail();

        $this->assertSame(34600111222, (int) $contact->phone);
        $this->assertSame('whatsapp:+34600111222', $contact->getWhatsAppNumber());
    }

    public function test_contact_batch_returns_per_record_results(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', [
                'records' => [
                    $this->contactPayload(),
                    $this->contactPayload(['source_reference_id' => 'ct-bad', 'name' => '']),
                    $this->contactPayload([
                        'source_reference_id' => 'ct-missing-co',
                        'enterprise_source_reference_id' => 'co-missing',
                    ]),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('failed', 2)
            ->assertJsonPath('results.1.status', 'failed')
            ->assertJsonPath('results.2.status', 'failed');

        $this->assertSame(1, Contact::withoutGlobalScopes()->count());
    }

    public function test_same_contact_source_id_can_exist_on_two_teams(): void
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
            ->postJson('/api/import/contacts', ['records' => [$this->contactPayload()]])
            ->assertOk()
            ->assertJsonPath('created', 1);
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/contacts', ['records' => [$this->contactPayload(['name' => 'Other Team Contact'])]])
            ->assertOk()
            ->assertJsonPath('created', 1);

        $this->assertSame(1, Contact::withoutGlobalScopes()->where('team_id', $teamA->id)->where('source_reference_id', 'ct-10')->count());
        $this->assertSame(1, Contact::withoutGlobalScopes()->where('team_id', $teamB->id)->where('source_reference_id', 'ct-10')->count());
    }

    public function test_contact_for_another_teams_company_is_rejected(): void
    {
        [, $tokenA] = $this->teamWithImportToken();
        [$teamB, $tokenB] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson('/api/import/contacts', ['records' => [$this->contactPayload()]])
            ->assertOk()
            ->assertJsonPath('failed', 1);

        $this->assertSame(0, Contact::withoutGlobalScopes()->where('team_id', $teamB->id)->count());
    }

    public function test_soft_deleted_contact_is_restored_on_upsert(): void
    {
        [$team, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/enterprises', ['records' => [$this->companyPayload()]])
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => [$this->contactPayload()]])
            ->assertOk();

        $contact = Contact::withoutGlobalScopes()->where('source_reference_id', 'ct-10')->firstOrFail();
        $contact->delete();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', [
                'records' => [$this->contactPayload(['name' => 'Ada Restored'])],
            ])
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $contact->refresh();
        $this->assertFalse($contact->trashed());
        $this->assertSame('Ada Restored', $contact->name);
        $this->assertSame($team->id, $contact->team_id);
    }

    public function test_contact_batch_larger_than_limit_is_rejected(): void
    {
        [, $token] = $this->teamWithImportToken();
        $records = [];

        for ($i = 1; $i <= 101; $i++)
        {
            $records[] = $this->contactPayload(['source_reference_id' => 'ct-'.$i]);
        }

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => $records])
            ->assertStatus(422);
    }

    public function test_empty_contact_batch_is_rejected(): void
    {
        [, $token] = $this->teamWithImportToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/import/contacts', ['records' => []])
            ->assertStatus(422);
    }
}
