<?php

namespace Tests\Unit\Services\Finance;

use App\Enums\TransactionType;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentType;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\PaymentReportingCurrencyService;
use App\Support\DemoTeam;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentReportingCurrencyServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentReportingCurrencyService $service;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $this->team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $this->team->id])->save();
        $user->assignRole('admin');

        $this->actingAs($user);

        $this->service = app(PaymentReportingCurrencyService::class);

        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'target_currency' => 'EUR',
            'rate' => 0.90,
            'date' => now()->toDateString(),
            'fetched_at' => now(),
        ]);
    }

    public function test_reporting_currency_uses_team_setting_when_configured(): void
    {
        $this->team->setSetting('finance_reporting_currency', 'USD', ['group' => 'finance']);

        $this->assertSame('USD', $this->service->reportingCurrencyForTeam($this->team));
    }

    public function test_demo_team_defaults_to_usd_when_reporting_currency_is_unset(): void
    {
        $this->team->forceFill(['name' => DemoTeam::TEAM_NAME])->save();

        $this->assertSame('USD', $this->service->reportingCurrencyForTeam($this->team->fresh()));
    }

    public function test_sum_approved_payments_converts_multiple_currencies_to_reporting_currency(): void
    {
        $this->team->setSetting('finance_reporting_currency', 'EUR', ['group' => 'finance']);

        $usdAccount = $this->createAccount('USD', 840);
        $eurAccount = $this->createAccount('EUR', 978);
        $paymentType = PaymentType::query()->create(['name' => 'Transfer']);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::EXPENSE,
            'date' => now()->toDateString(),
            'account_id' => $usdAccount->id,
            'type_id' => $paymentType->id,
            'amount' => 100,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::EXPENSE,
            'date' => now()->toDateString(),
            'account_id' => $eurAccount->id,
            'type_id' => $paymentType->id,
            'amount' => 50,
            'status' => 2,
            'source_provider' => 'manual',
        ]);

        $this->assertSame(2, Payment::withoutGlobalScopes()->count());
        $this->assertNotSame($usdAccount->id, $eurAccount->id);

        $query = Payment::withoutGlobalScope('team')
            ->where('payments.team_id', $this->team->id)
            ->where('payments.transaction_type', TransactionType::EXPENSE)
            ->where('payments.status', 2);

        $sums = $this->service->sumsByCurrency($query);

        $this->assertEqualsCanonicalizing(
            ['EUR' => 50.0, 'USD' => 100.0],
            $sums,
        );

        $total = $this->service->sumApprovedPaymentsConverted(
            TransactionType::EXPENSE,
            'EUR',
        );

        $this->assertSame('140.00', number_format($total, 2, '.', ''));
    }

    public function test_sum_uses_invoice_currency_when_account_has_no_currency(): void
    {
        $this->team->setSetting('finance_reporting_currency', 'EUR', ['group' => 'finance']);

        $stripeAccount = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'code' => 'stripe',
            'name' => 'Stripe',
            'currency_id' => null,
            'status' => 1,
        ]);
        $paymentType = PaymentType::query()->create(['name' => 'Stripe']);
        $eurId = (int) Currency::query()->where('code', 'EUR')->value('id');

        $enterprise = \App\Models\Enterprise::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'name' => 'Client',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = \App\Models\Invoice::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'INV-STRIPE-1',
            'date' => now()->toDateString(),
            'gross_amount' => 100,
            'total_amount' => 100,
            'balance' => 0,
            'status' => 2,
            'currency_id' => $eurId,
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => now()->toDateString(),
            'account_id' => $stripeAccount->id,
            'invoice_id' => $invoice->id,
            'type_id' => $paymentType->id,
            'amount' => 100,
            'status' => 2,
            'source_provider' => 'stripe',
        ]);

        $total = $this->service->sumApprovedPaymentsConverted(
            TransactionType::INCOME,
            'EUR',
            fn ($query) => $query->whereYear('payments.date', now()->year),
        );

        $this->assertSame(100.0, $total);
    }

    public function test_sum_payments_includes_all_statuses_and_skips_unknown_currency(): void
    {
        $this->team->setSetting('finance_reporting_currency', 'EUR', ['group' => 'finance']);

        $eurAccount = $this->createAccount('EUR', 978);
        $usdAccount = $this->createAccount('USD', 840);
        $paymentType = PaymentType::query()->create(['name' => 'Transfer']);
        $unknownAccount = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'code' => 'mp-unknown',
            'name' => 'Mercado Pago',
            'currency_id' => null,
            'status' => 1,
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => now()->toDateString(),
            'account_id' => $eurAccount->id,
            'type_id' => $paymentType->id,
            'amount' => 100,
            'status' => 4,
            'source_provider' => 'manual',
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => now()->toDateString(),
            'account_id' => $usdAccount->id,
            'type_id' => $paymentType->id,
            'amount' => 100,
            'status' => 9,
            'source_provider' => 'manual',
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => now()->toDateString(),
            'account_id' => $unknownAccount->id,
            'type_id' => $paymentType->id,
            'amount' => 19261.80,
            'status' => 2,
            'source_provider' => 'mercadopago',
        ]);

        $approvedOnly = $this->service->sumPaymentsConverted(
            TransactionType::INCOME,
            'EUR',
            approvedOnly: true,
        );
        $allStatuses = $this->service->sumPaymentsConverted(
            TransactionType::INCOME,
            'EUR',
            approvedOnly: false,
        );

        $this->assertSame(0.0, $approvedOnly);
        $this->assertSame('190.00', number_format($allStatuses, 2, '.', ''));
    }

    public function test_account_balances_only_include_active_accounts(): void
    {
        $active = $this->createAccount('EUR', 978);
        $inactive = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'code' => 'eur-inactive',
            'name' => 'Inactive EUR',
            'currency_id' => 978,
            'status' => 0,
        ]);

        $balances = $this->service->accountBalancesForDisplay();

        $this->assertTrue($balances->contains(fn (array $row): bool => (int) $row['id'] === (int) $active->id));
        $this->assertFalse($balances->contains(fn (array $row): bool => (int) $row['id'] === (int) $inactive->id));
    }

    private function createAccount(string $code, int $currencyId): PaymentAccount
    {
        Currency::query()->updateOrCreate(
            ['code' => $code],
            ['name' => $code, 'symbol' => $code, 'status' => true],
        );

        return PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'code' => strtolower($code).'-main',
            'name' => $code.' account',
            'currency_id' => $currencyId,
            'status' => 1,
        ]);
    }
}
