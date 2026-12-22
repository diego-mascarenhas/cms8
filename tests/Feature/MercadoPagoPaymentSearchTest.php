<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Enterprise;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentSync;
use App\Models\PaymentType;
use App\Models\User;
use App\Services\Billing\MercadoPagoPaymentSyncUpserter;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MercadoPagoPaymentSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            PaymentTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_search_finds_an_old_unassigned_payment_by_operation_code_or_note(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();

        foreach (range(1, 45) as $index)
        {
            $this->makeSync($team->id, 'recent-'.$index, now()->subMinutes($index)->toDateTimeString(), 'Transferencia reciente '.$index);
        }

        $target = $this->makeSync($team->id, '193270188806', '2026-01-15 10:00:00', '0005-1345', [
            'transaction_details' => [
                'transaction_id' => 'LMORZP90G6K5ELJRNEGJ46',
            ],
        ]);

        foreach (['193270188806', 'LMORZP90G6K5ELJRNEGJ46', '0005-1345'] as $term)
        {
            $response = $this->actingAs($user)->getJson(route('payments.syncs.mercadopago.search', ['q' => $term]));

            $response->assertOk();
            $ids = collect($response->json('results'))->pluck('id')->all();
            $this->assertSame([(int) $target->id], $ids, $term);
            $this->assertStringContainsString('0005-1345', (string) $response->json('results.0.text'));
            $this->assertSame('193270188806', $response->json('results.0.operation_number'));
            $this->assertSame('LMORZP90G6K5ELJRNEGJ46', $response->json('results.0.identification_code'));
        }
    }

    public function test_search_finds_an_assigned_payment_by_operation_prefix_or_identification_code(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();

        $target = $this->makeSync($team->id, '186899450961', '2026-11-05 18:54:26', 'Bank Transfer', [
            'transaction_details' => [
                'transaction_id' => 'L18MKX9RPDOL37GE2O6WYV',
            ],
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Constructora Magallanes',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'mp',
            'name' => 'Mercado Pago',
            'currency_id' => 32,
            'status' => 1,
        ]);
        $type = PaymentType::query()->create(['name' => 'MercadoPago']);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => '2026-11-05',
            'account_id' => $account->id,
            'type_id' => $type->id,
            'amount' => 41818.18,
            'remarks' => 'Ref: L18MKX9RPDOL37GE2O6WYV',
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '186899450961',
        ]);

        foreach (['186', '186899450961', 'L18MKX9RPDOL37GE2O6WYV'] as $term)
        {
            $response = $this->actingAs($user)->getJson(route('payments.syncs.mercadopago.search', ['q' => $term]));

            $response->assertOk();
            $this->assertSame([(int) $target->id], collect($response->json('results'))->pluck('id')->all(), $term);
            $this->assertTrue((bool) $response->json('results.0.disabled'), $term);
            $this->assertTrue((bool) $response->json('results.0.assigned'), $term);
            $this->assertStringContainsString('Constructora Magallanes', (string) $response->json('results.0.text'));
            $this->assertSame('186899450961', $response->json('results.0.operation_number'));
            $this->assertSame('L18MKX9RPDOL37GE2O6WYV', $response->json('results.0.identification_code'));
        }
    }

    public function test_search_fetches_a_missing_operation_from_mercadopago(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        $team->setSetting('mercadopago_access_token', 'APP_USR-test-token', [
            'group' => 'mercadopago',
            'type' => 'password',
            'is_encrypted' => true,
        ]);

        Http::fake([
            'api.mercadopago.com/v1/payments/193270188806' => Http::response([
                'id' => 193270188806,
                'status' => 'approved',
                'currency_id' => 'ARS',
                'transaction_amount' => 14326.99,
                'transaction_amount_refunded' => 0,
                'description' => '0005-1345',
                'date_created' => '2026-12-09T12:00:00.000-03:00',
                'date_approved' => '2026-12-09T12:00:05.000-03:00',
                'operation_type' => 'account_fund',
                'transaction_details' => [
                    'transaction_id' => 'LMORZP90G6K5ELJRNEGJ46',
                ],
                'payer' => [
                    'id' => 616106613,
                ],
                'collector_id' => 616106613,
            ], 200),
        ]);

        $response = $this->actingAs($user)->getJson(route('payments.syncs.mercadopago.search', [
            'q' => '193270188806',
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('results'));
        $this->assertStringContainsString('193270188806', (string) $response->json('results.0.text'));
        $this->assertStringContainsString('0005-1345', (string) $response->json('results.0.text'));
        $this->assertStringContainsString('LMORZP90G6K5ELJRNEGJ46', (string) $response->json('results.0.text'));

        $this->assertNotNull(PaymentSync::query()->where('external_id', '193270188806')->first());
    }

    public function test_payments_index_search_returns_unassigned_matches_and_imported_reference(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();

        $sync = $this->makeSync($team->id, '193270188806', '2026-12-09 12:00:00', '0005-1345', [
            'transaction_details' => [
                'transaction_id' => 'LMORZP90G6K5ELJRNEGJ46',
            ],
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'MPSLICA',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'bank',
            'name' => 'Banco',
            'currency_id' => 32,
            'status' => 1,
        ]);
        $type = PaymentType::query()->create(['name' => 'Transfer']);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => '2026-12-01',
            'account_id' => $account->id,
            'type_id' => $type->id,
            'amount' => 10,
            'remarks' => 'Ref: OTHERCODE1234567890',
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '111222333444',
        ]);

        $response = $this->actingAs($user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('payments.index', $this->dataTablesQuery('0005-1345')));

        $response->assertOk();
        $this->assertSame([(int) $sync->id], collect($response->json('mercadopago_matches'))->pluck('id')->all());
        $this->assertStringContainsString(
            route('payments.syncs.mercadopago.assign', $sync),
            (string) $response->json('mercadopago_matches.0.assign_url'),
        );

        $imported = $this->actingAs($user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('payments.index', $this->dataTablesQuery('OTHERCODE1234567890')));

        $imported->assertOk();
        $this->assertSame(1, (int) $imported->json('recordsFiltered'));
        $this->assertStringContainsString('111222333444', (string) data_get($imported->json('data.0'), 'source_reference_id'));
    }

    public function test_upsert_realigns_the_id_sequence_when_it_is_behind_max_id(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        unset($user);

        $this->makeSync($team->id, 'existing-1', '2026-01-01 10:00:00', 'Bank Transfer');

        if (DB::getDriverName() === 'sqlite')
        {
            DB::table('sqlite_sequence')->where('name', 'payment_syncs')->update(['seq' => 0]);
        }

        $sync = app(MercadoPagoPaymentSyncUpserter::class)->upsertFromPayload($team->id, [
            'id' => 193270188066,
            'status' => 'approved',
            'currency_id' => 'ARS',
            'transaction_amount' => 14326.99,
            'transaction_amount_refunded' => 0,
            'description' => 'Bank Transfer',
            'date_created' => '2026-12-04T08:46:59.000-04:00',
            'point_of_interaction' => [
                'transaction_data' => [
                    'e2e_id' => 'LMORZP90G6K5ELJRNEGJ46',
                    'transaction_id' => 'LMORZP90G6K5ELJRNEGJ46',
                ],
            ],
        ]);

        $this->assertInstanceOf(PaymentSync::class, $sync);
        $this->assertSame('193270188066', (string) $sync->external_id);
        $this->assertSame('LMORZP90G6K5ELJRNEGJ46', $sync->identificationCode());
        $this->assertTrue(
            PaymentSync::query()->where('external_id', '193270188066')->where('team_id', $team->id)->exists(),
        );
    }

    public function test_sync_command_can_limit_the_api_query_to_approved_payments(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        unset($user);

        $team->setSetting('mercadopago_access_token', 'APP_USR-test-token', [
            'group' => 'mercadopago',
            'type' => 'password',
            'is_encrypted' => true,
        ]);

        Http::fake([
            'api.mercadopago.com/v1/payments/search*' => Http::response([
                'paging' => ['total' => 0, 'limit' => 50, 'offset' => 0],
                'results' => [],
            ], 200),
        ]);

        $this->artisan('mercadopago:sync-payments', [
            '--team_id' => $team->id,
            '--limit' => 10,
            '--status' => 'approved',
        ])->assertSuccessful();

        Http::assertSent(function ($request): bool
        {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['status'] ?? null) === 'approved';
        });
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function makeSync(int $teamId, string $externalId, string $chargedAt, string $description, array $raw = []): PaymentSync
    {
        return PaymentSync::query()->create([
            'team_id' => $teamId,
            'provider' => 'mercadopago',
            'external_id' => $externalId,
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 1432699,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 1432699,
            'description' => $description,
            'charge_created_at' => $chargedAt,
            'last_synced_at' => now(),
            'raw_payload' => $raw,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dataTablesQuery(string $search): array
    {
        $column = function (string $data, bool $searchable = true, bool $orderable = true): array
        {
            return [
                'data' => $data,
                'name' => $data,
                'searchable' => $searchable ? 'true' : 'false',
                'orderable' => $orderable ? 'true' : 'false',
                'search' => ['value' => '', 'regex' => 'false'],
            ];
        };

        return [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => $search, 'regex' => 'false'],
            'order' => [['column' => 2, 'dir' => 'desc']],
            'columns' => [
                $column('id', false),
                $column('transaction_indicator', false, false),
                $column('date'),
                $column('invoice_id'),
                $column('enterprise_id', true, false),
                $column('account_id'),
                $column('type_id'),
                $column('source_reference_id', true, false),
                $column('amount'),
                $column('status'),
                $column('action', false, false),
            ],
        ];
    }

    /**
     * @return array{0: User, 1: \App\Models\Team}
     */
    private function makeAdminWithTeam(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user, $team];
    }
}
