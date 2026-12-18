<?php

namespace Tests\Unit\Services\Finance;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentSync;
use App\Models\PaymentType;
use App\Models\User;
use App\Services\Finance\InvoicePaymentDetailService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePaymentDetailServiceTest extends TestCase
{
    use RefreshDatabase;

    private InvoicePaymentDetailService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
            PaymentTypeSeeder::class,
        ]);

        $this->service = app(InvoicePaymentDetailService::class);
    }

    public function test_it_returns_linked_payment_method_and_account(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'bank',
            'name' => 'Cuenta EUR',
            'symbol' => '€',
            'currency_id' => 978,
            'status' => 1,
        ]);

        $type = PaymentType::query()->create([
            'name' => 'Transferencia',
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-001',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 192,
            'discount' => 76.8,
            'total_amount' => 115.2,
            'balance' => 0,
            'status' => 2,
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'invoice_id' => $invoice->id,
            'transaction_type' => 'income',
            'date' => now()->toDateString(),
            'account_id' => $account->id,
            'type_id' => $type->id,
            'amount' => 115.2,
            'status' => 2,
        ]);

        $details = $this->service->forInvoice($invoice);

        $this->assertCount(1, $details);
        $this->assertSame('Transferencia', $details->first()['method']);
        $this->assertSame('Cuenta EUR', $details->first()['account']);
        $this->assertSame(115.2, $details->first()['amount']);
        $this->assertSame('EUR', $details->first()['currency_code']);
    }

    public function test_it_falls_back_to_stripe_payment_sync_when_core_payment_is_missing(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-0682',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 192,
            'discount' => 76.8,
            'total_amount' => 115.2,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_test_invoice',
        ]);

        PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'ch_test_charge',
            'status' => 'succeeded',
            'currency' => 'EUR',
            'amount_net_cents' => 11520,
            'invoice_external_id' => 'in_test_invoice',
            'description' => 'Hosting example',
            'charge_created_at' => now(),
            'last_synced_at' => now(),
        ]);

        $details = $this->service->forInvoice($invoice);

        $this->assertCount(1, $details);
        $this->assertSame('Stripe', $details->first()['method']);
        $this->assertSame('Stripe', $details->first()['account']);
        $this->assertSame(115.2, $details->first()['amount']);
    }

    public function test_it_imports_mercadopago_payment_linked_via_stripe_out_of_band_metadata(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Hygeia',
            'type_id' => 1,
            'status_id' => 1,
            'code' => 'cus_mp_oob',
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-0950',
            'date' => now()->toDateString(),
            'gross_amount' => 10608.16,
            'discount' => 0,
            'total_amount' => 10608.16,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_stripe_mp_oob',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_stripe_mp_oob',
            'customer_id' => 'cus_mp_oob',
            'number' => '0005-0950',
            'status' => 'paid',
            'currency' => 'ars',
            'total' => 10608.16,
            'paid' => true,
            'invoice_created_at' => now(),
            'last_synced_at' => now(),
            'raw_payload' => [
                'metadata' => [
                    'payment_method' => 'MercadoPago',
                    'payment_reference' => '76V4MR2Z8P4VPR389DEZOL',
                    'source_provider' => 'mercadopago',
                ],
            ],
        ]);

        PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => '169690439304',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 1060816,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 1060816,
            'charge_created_at' => now(),
            'last_synced_at' => now(),
            'raw_payload' => [
                'operation_type' => 'account_fund',
                'transaction_details' => [
                    'transaction_id' => '76V4MR2Z8P4VPR389DEZOL',
                ],
            ],
        ]);

        $details = $this->service->forInvoice($invoice);

        $this->assertCount(1, $details);
        $this->assertSame('MercadoPago', $details->first()['method']);
        $this->assertEqualsWithDelta(10608.16, $details->first()['amount'], 0.01);
        $this->assertNotNull($details->first()['id']);

        $this->assertDatabaseHas('payments', [
            'team_id' => $team->id,
            'invoice_id' => $invoice->id,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '169690439304',
        ]);

        $mercadopago = $details->first()['mercadopago'];
        $this->assertSame('76V4MR2Z8P4VPR389DEZOL', $mercadopago['identification_code']);
        $this->assertSame('169690439304', $mercadopago['operation_number']);
    }

    public function test_it_exposes_mercadopago_payer_channel_and_cbu_when_available(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'mp-ars',
            'name' => 'Mercado Pago ARS',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $type = PaymentType::query()->findOrFail(12);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-002',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 41818.18,
            'discount' => 0,
            'total_amount' => 41818.18,
            'balance' => 0,
            'status' => 2,
        ]);

        PaymentSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'mercadopago',
            'external_id' => '166972675399',
            'status' => 'approved',
            'currency' => 'ARS',
            'amount_cents' => 4181818,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 4181818,
            'charge_created_at' => now(),
            'last_synced_at' => now(),
            'raw_payload' => [
                'payment_method_id' => 'cvu',
                'payment_type_id' => 'bank_transfer',
                'payer' => [
                    'email' => 'diego@example.com',
                ],
                'transaction_details' => [
                    'transaction_id' => 'LMORZP90GKOJZW65NEGJ46',
                ],
                'point_of_interaction' => [
                    'transaction_data' => [
                        'e2e_id' => 'LMORZP90GKOJZW65NEGJ46',
                        'bank_info' => [
                            'payer' => [
                                'account_alias' => 'mi.alias.cbu',
                            ],
                        ],
                    ],
                ],
                'settlement_payer' => [
                    'name' => 'Diego Mascarenhas',
                    'id_type' => 'CUIT',
                    'id_number' => '20250242000',
                ],
            ],
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'invoice_id' => $invoice->id,
            'transaction_type' => 'income',
            'date' => now()->toDateString(),
            'account_id' => $account->id,
            'type_id' => $type->id,
            'amount' => 41818.18,
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '166972675399',
        ]);

        $details = $this->service->forInvoice($invoice);

        $mercadopago = $details->first()['mercadopago'];
        $this->assertSame('Diego Mascarenhas', $mercadopago['payer_name']);
        $this->assertSame('Transferencia bancaria (CVU)', $mercadopago['payment_channel']);
        $this->assertSame('166972675399', $mercadopago['operation_number']);
        $this->assertSame('LMORZP90GKOJZW65NEGJ46', $mercadopago['identification_code']);
        $this->assertSame('mi.alias.cbu', $mercadopago['cbu']);
    }

    public function test_it_shows_a_manually_typed_operation_when_the_sync_is_missing(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'mp',
            'name' => 'Mercado Pago',
            'symbol' => '$',
            'currency_id' => 32,
            'status' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-030',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 5000,
            'discount' => 0,
            'total_amount' => 5000,
            'balance' => 0,
            'status' => 2,
        ]);

        Payment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'transaction_type' => \App\Enums\TransactionType::INCOME,
            'date' => now()->toDateString(),
            'invoice_id' => $invoice->id,
            'account_id' => $account->id,
            'type_id' => 12,
            'amount' => 5000,
            'remarks' => 'Ref: MANUALCODE123',
            'status' => 2,
            'source_provider' => 'mercadopago',
            'source_reference_id' => '555000111:'.$invoice->id,
        ]);

        $details = $this->service->forInvoice($invoice);
        $mercadopago = $details->first()['mercadopago'];

        $this->assertSame('555000111', $mercadopago['operation_number']);
        $this->assertSame('MANUALCODE123', $mercadopago['identification_code']);
    }
}
