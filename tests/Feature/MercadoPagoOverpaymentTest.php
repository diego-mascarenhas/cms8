<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentSync;
use App\Models\User;
use App\Services\Billing\MercadoPagoPaymentImportService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MercadoPagoOverpaymentTest extends TestCase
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

    public function test_invoice_amount_field_uses_local_decimal_format(): void
    {
        [$user, $invoice] = $this->makeClientWithInvoice('F-100', 15918.88);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('id="amount"', false)
            ->assertSee('inputmode="decimal"', false)
            ->assertSee('value="15.918,88"', false)
            ->assertDontSee('value="15918.88"', false);
    }

    public function test_payment_amount_accepts_comma_decimals(): void
    {
        [$user, $invoice, $account] = $this->makeClientWithInvoice('F-101', 100, withCash: true);

        $this->actingAs($user)
            ->post(route('invoice.payments.store', $invoice), [
                'amount' => '100,00',
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 1,
            ])
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $this->assertSame(0.0, (float) $invoice->fresh()->balance);
    }

    public function test_linking_a_larger_payment_settles_the_invoice_and_leaves_the_rest_in_observation(): void
    {
        [$user, $invoice, $account, $enterprise] = $this->makeClientWithInvoice('F-102', 15918.88, withMercadoPago: true);
        $sync = $this->makeSync($invoice->team_id, '187537388626', 3183776);

        $payment = app(MercadoPagoPaymentImportService::class)->importFromPaymentSync(
            $sync,
            forceEnterpriseId: $enterprise->id,
            forceInvoiceIds: [$invoice->id],
        );

        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame(15918.88, (float) $payment->fresh()->amount);
        $this->assertSame(0.0, (float) $invoice->fresh()->balance);

        $observation = Payment::withoutGlobalScopes()
            ->where('team_id', $invoice->team_id)
            ->whereNull('invoice_id')
            ->where('source_reference_id', '187537388626:observation')
            ->first();

        $this->assertInstanceOf(Payment::class, $observation);
        $this->assertSame(15918.88, (float) $observation->amount);
        $this->assertStringContainsString('187537388626', (string) $observation->remarks);

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee(__('invoice_payment.observation_title'), false)
            ->assertSee('15.918,88', false);
    }

    public function test_resync_distributes_an_oversized_linked_payment_across_unpaid_invoices(): void
    {
        [$user, $first, $account, $enterprise] = $this->makeClientWithInvoice('0005-1265', 15918.88, withMercadoPago: true);
        $second = Invoice::withoutGlobalScopes()->create([
            'team_id' => $first->team_id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-1342',
            'date' => now()->addMonth()->toDateString(),
            'due_date' => now()->addMonth()->addDays(10)->toDateString(),
            'gross_amount' => 15918.88,
            'discount' => 0,
            'total_amount' => 15918.88,
            'balance' => 15918.88,
            'status' => 1,
        ]);

        $this->makeSync($first->team_id, '187537388626', 3183776);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $first->team_id,
            'enterprise_id' => $enterprise->id,
            'transaction_type' => TransactionType::INCOME,
            'date' => '2026-11-03',
            'invoice_id' => $first->id,
            'account_id' => $account->id,
            'type_id' => 12,
            'amount' => 31837.76,
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '187537388626',
        ]);

        $this->actingAs($user)
            ->post(route('invoice.resync-payment', $first))
            ->assertRedirect(route('invoice.show', $first->id))
            ->assertSessionHas('success');

        $first->refresh();
        $second->refresh();

        $this->assertSame(0.0, (float) $first->balance);
        $this->assertSame(2, (int) $first->status);
        $this->assertSame(0.0, (float) $second->balance);
        $this->assertSame(2, (int) $second->status);

        $this->assertSame(15918.88, (float) Payment::withoutGlobalScopes()->where('invoice_id', $first->id)->value('amount'));
        $this->assertSame(15918.88, (float) Payment::withoutGlobalScopes()->where('invoice_id', $second->id)->value('amount'));
        $this->assertSame(0, Payment::withoutGlobalScopes()
            ->where('team_id', $first->team_id)
            ->whereNull('invoice_id')
            ->where('status', '!=', 0)
            ->where('amount', '>', 0)
            ->count());
    }

    /**
     * @return array{0: User, 1: Invoice, 2: PaymentAccount, 3: Enterprise}
     */
    private function makeClientWithInvoice(string $number, float $amount, bool $withCash = false, bool $withMercadoPago = false): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Mix Vassallo',
        ]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => $withMercadoPago ? 'mp' : 'cash-ars',
            'name' => $withMercadoPago ? 'Mercado Pago' : 'Efectivo',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        if ($withCash && ! $withMercadoPago)
        {
            $account->forceFill(['code' => 'cash-ars'])->save();
        }

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => $number,
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => $amount,
            'discount' => 0,
            'total_amount' => $amount,
            'balance' => $amount,
            'status' => 1,
        ]);

        return [$user, $invoice, $account, $enterprise];
    }

    private function makeSync(int $teamId, string $externalId, int $cents): PaymentSync
    {
        return PaymentSync::query()->create([
            'team_id' => $teamId,
            'provider' => 'mercadopago',
            'external_id' => $externalId,
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => $cents,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => $cents,
            'charge_created_at' => '2026-11-03 12:00:00',
            'last_synced_at' => now(),
            'raw_payload' => [],
        ]);
    }
}
