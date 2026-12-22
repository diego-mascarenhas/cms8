<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentType;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentIndexTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            PaymentTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_payments_index_shows_date_and_invoice_under_account_with_company_account_filters(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        $account = $this->makeAccount($team, 'Mercado Pago');
        $clientAccount = $this->makeAccount($team, '007 Recors', ['status' => 0]);
        $invoice = $this->makeInvoice($team, '0005-1369');
        $this->makePayment($team, $account, $invoice, [
            'date' => '2026-12-21',
            'status' => 2,
            'source_reference_id' => '195484519647',
        ]);

        $page = $this->actingAs($user)
            ->get(route('payments.index'))
            ->assertOk()
            ->assertSee('id="payment-account-filter"', false)
            ->assertSee('id="payment-status-filter"', false)
            ->assertSee('form-control select2', false)
            ->assertSee('Mercado Pago', false)
            ->assertDontSee('007 Recors', false)
            ->assertDontSee('id="payment-status-filter" value="all"', false)
            ->assertDontSee('>'.__('Type').'<', false)
            ->assertSee('minimumResultsForSearch: Infinity', false);

        $this->assertStringContainsString("$('#payment-account-filter')", $page->getContent());
        $this->assertStringContainsString("$('#payment-status-filter')", $page->getContent());
        $this->assertStringContainsString('payment-table-filters', $page->getContent());
        $this->assertMatchesRegularExpression(
            '/id="payment-account-filter"[\s\S]*?<\/select>/',
            $page->getContent(),
        );
        preg_match('/id="payment-account-filter"[\s\S]*?<\/select>/', $page->getContent(), $accountSelect);
        $this->assertStringContainsString('Mercado Pago', $accountSelect[0] ?? '');
        $this->assertStringNotContainsString('007 Recors', $accountSelect[0] ?? '');
        $this->assertStringNotContainsString('value="'.$clientAccount->id.'"', $accountSelect[0] ?? '');

        $response = $this->actingAs($user)->withHeaders($this->ajaxHeaders())
            ->get(route('payments.index', $this->dataTablesQuery()));

        $response->assertOk();
        $this->assertSame('21/12/2026', (string) data_get($response->json('data.0'), 'date'));
        $accountCell = (string) data_get($response->json('data.0'), 'account_id');
        $this->assertStringContainsString('Mercado Pago', $accountCell);
        $this->assertStringContainsString('0005-1369', $accountCell);
        $this->assertStringContainsString('<small class="text-muted">', $accountCell);
        $this->assertTrue(strpos($accountCell, 'Mercado Pago') < strpos($accountCell, '0005-1369'));
    }

    public function test_payments_index_filters_by_account_and_status(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        $mercadoPago = $this->makeAccount($team, 'Mercado Pago');
        $cajaRural = $this->makeAccount($team, 'Caja Rural');
        $approvedInvoice = $this->makeInvoice($team, '0005-1369');
        $pendingInvoice = $this->makeInvoice($team, '0005-1233');
        $otherAccountInvoice = $this->makeInvoice($team, '0005-1244');

        $approved = $this->makePayment($team, $mercadoPago, $approvedInvoice, [
            'status' => 2,
            'source_reference_id' => 'mp-approved',
        ]);
        $this->makePayment($team, $mercadoPago, $pendingInvoice, [
            'status' => 3,
            'source_reference_id' => 'mp-pending',
        ]);
        $this->makePayment($team, $cajaRural, $otherAccountInvoice, [
            'status' => 2,
            'source_reference_id' => 'bank-approved',
        ]);

        $accountFiltered = $this->actingAs($user)->withHeaders($this->ajaxHeaders())
            ->get(route('payments.index', $this->dataTablesQuery([
                'account_filter' => (string) $mercadoPago->id,
            ])));

        $accountFiltered->assertOk();
        $this->assertSame(2, (int) $accountFiltered->json('recordsFiltered'));
        $this->assertEqualsCanonicalizing(
            ['mp-approved', 'mp-pending'],
            collect($accountFiltered->json('data'))->pluck('source_reference_id')->all(),
        );

        $statusFiltered = $this->actingAs($user)->withHeaders($this->ajaxHeaders())
            ->get(route('payments.index', $this->dataTablesQuery([
                'status_filter' => '2',
            ])));

        $statusFiltered->assertOk();
        $this->assertSame(2, (int) $statusFiltered->json('recordsFiltered'));
        $this->assertEqualsCanonicalizing(
            ['mp-approved', 'bank-approved'],
            collect($statusFiltered->json('data'))->pluck('source_reference_id')->all(),
        );

        $combined = $this->actingAs($user)->withHeaders($this->ajaxHeaders())
            ->get(route('payments.index', $this->dataTablesQuery([
                'account_filter' => (string) $mercadoPago->id,
                'status_filter' => '2',
            ])));

        $combined->assertOk();
        $this->assertSame(1, (int) $combined->json('recordsFiltered'));
        $this->assertSame('mp-approved', (string) data_get($combined->json('data.0'), 'source_reference_id'));
        $this->assertSame((int) $approved->id, (int) data_get($combined->json('data.0'), 'id'));
    }

    public function test_payment_account_movements_keep_date_and_invoice_in_separate_columns(): void
    {
        [$user, $team] = $this->makeAdminWithTeam();
        $account = $this->makeAccount($team, 'Caja Rural');
        $invoice = $this->makeInvoice($team, '0005-1244');
        $this->makePayment($team, $account, $invoice, [
            'date' => '2026-12-15',
            'status' => 2,
        ]);

        $this->actingAs($user)
            ->get(route('payment-account.show', $account))
            ->assertOk()
            ->assertDontSee('>'.__('Type').'<', false);

        $response = $this->actingAs($user)->withHeaders($this->ajaxHeaders())
            ->get(route('payment-account.show', [$account] + $this->dataTablesQuery([], false)));

        $response->assertOk();
        $this->assertSame('15/12/2026', (string) data_get($response->json('data.0'), 'date'));
        $this->assertStringContainsString('0005-1244', (string) data_get($response->json('data.0'), 'invoice_id'));
        $this->assertStringNotContainsString('15/12/2026', (string) data_get($response->json('data.0'), 'invoice_id'));
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function makeAdminWithTeam(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return [$user->fresh(), $team];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAccount(Team $team, string $name, array $overrides = []): PaymentAccount
    {
        return PaymentAccount::withoutGlobalScopes()->create(array_merge([
            'team_id' => $team->id,
            'code' => strtoupper(substr(preg_replace('/\s+/', '', $name) ?? 'ACC', 0, 8)),
            'name' => $name,
            'currency_id' => 978,
            'status' => 1,
        ], $overrides));
    }

    private function makeInvoice(Team $team, string $number): Invoice
    {
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente '.$number,
            'type_id' => 1,
            'status_id' => 1,
        ]);

        return Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => $number,
            'date' => '2026-12-21',
            'due_date' => '2026-12-31',
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 0,
            'status' => 2,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePayment(Team $team, PaymentAccount $account, Invoice $invoice, array $overrides = []): Payment
    {
        $type = PaymentType::query()->first() ?? PaymentType::query()->create(['name' => 'Transfer']);

        return Payment::withoutGlobalScopes()->create(array_merge([
            'team_id' => $team->id,
            'enterprise_id' => $invoice->enterprise_id,
            'invoice_id' => $invoice->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => '2026-12-21',
            'account_id' => $account->id,
            'type_id' => $type->id,
            'amount' => 100,
            'status' => 2,
            'source_reference_id' => 'ref-'.$invoice->number,
        ], $overrides));
    }

    /**
     * @return array<string, string>
     */
    private function ajaxHeaders(): array
    {
        return [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function dataTablesQuery(array $extra = [], bool $includeAccount = true): array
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

        $columns = [
            $column('id', false),
            $column('transaction_indicator', false, false),
            $column('date'),
        ];

        if (! $includeAccount)
        {
            $columns[] = $column('invoice_id');
        }

        $columns[] = $column('enterprise_id', true, false);

        if ($includeAccount)
        {
            $columns[] = $column('account_id');
        }

        $columns[] = $column('source_reference_id', true, false);
        $columns[] = $column('amount');
        $columns[] = $column('status');

        return array_merge([
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 2, 'dir' => 'desc']],
            'columns' => $columns,
        ], $extra);
    }
}
