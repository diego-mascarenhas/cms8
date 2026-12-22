<?php

namespace Tests\Feature;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Enterprise;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentSync;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\BankStatementAssignmentSuggestionService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BankStatementSuggestionPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            PaymentTypeSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
    }

    public function test_reconcile_reuses_the_stored_suggestion_until_locate_is_requested(): void
    {
        [$user, $bank, $statement, $line, $invoice] = $this->seedClientCreditLine(100, 100);

        $this->actingAs($user)
            ->get(route('payment-account.statements.reconcile', [$bank, $statement]))
            ->assertOk()
            ->assertSee('F-STORE-001', false)
            ->assertSee(__('Localizar factura'));

        $line->refresh();
        $this->assertNotNull($line->suggestion_processed_at);
        $this->assertSame('F-STORE-001', $line->suggestion_payload['suggested_invoice_number'] ?? null);
        $processedAt = $line->suggestion_processed_at?->toDateTimeString();

        $invoice->forceFill(['number' => 'F-STORE-CHANGED'])->save();

        $this->actingAs($user)
            ->get(route('payment-account.statements.reconcile', [$bank, $statement]))
            ->assertOk()
            ->assertSee('F-STORE-001', false)
            ->assertDontSee('F-STORE-CHANGED', false);

        $line->refresh();
        $this->assertSame($processedAt, $line->suggestion_processed_at?->toDateTimeString());
        $this->assertSame('F-STORE-001', $line->suggestion_payload['suggested_invoice_number'] ?? null);

        $this->actingAs($user)
            ->post(route('payment-account.statements.lines.locate-invoice', [$bank, $statement, $line]))
            ->assertRedirect(route('payment-account.statements.reconcile', [$bank, $statement, 'filter' => 'open']));

        $line->refresh();
        $this->assertSame('F-STORE-CHANGED', $line->suggestion_payload['suggested_invoice_number'] ?? null);
    }

    public function test_inexact_amount_is_interpreted_without_preselecting_the_invoice(): void
    {
        [$user, $bank, $statement, $line] = $this->seedClientCreditLine(80, 100);

        $this->actingAs($user)
            ->get(route('payment-account.statements.reconcile', [$bank, $statement]))
            ->assertOk()
            ->assertSee(__('importe distinto'), false)
            ->assertSee('Catapulta Editores', false);

        $line->refresh();
        $this->assertFalse((bool) ($line->suggestion_payload['preselect_invoice'] ?? true));

        $suggestion = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line->fresh(),
            (int) $user->current_team_id,
            '',
            (int) $bank->id,
        );

        $this->assertFalse((bool) ($suggestion['amount_exact'] ?? true));
        $this->assertFalse((bool) ($suggestion['preselect_invoice'] ?? true));
        $this->assertStringContainsString('Asignala a mano', (string) ($suggestion['suggestion_reason'] ?? ''));
    }

    public function test_locate_matches_a_usd_invoice_after_currency_conversion(): void
    {
        [$user, $bank, $statement, $line] = $this->seedClientCreditLine(92, 100, invoiceCurrencyId: 840);

        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'target_currency' => 'EUR',
            'rate' => 0.92,
            'date' => '2026-09-20',
            'fetched_at' => now(),
        ]);

        $suggestion = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line,
            (int) $user->current_team_id,
            '',
            (int) $bank->id,
            persist: true,
            force: true,
        );

        $this->assertTrue((bool) ($suggestion['amount_exact'] ?? false));
        $this->assertTrue((bool) ($suggestion['preselect_invoice'] ?? false));
        $this->assertSame('F-STORE-001', $suggestion['suggested_invoice_number'] ?? null);
    }

    public function test_history_and_provider_charge_are_used_when_locating(): void
    {
        [$user, $bank, $statement, $line, $invoice, $enterprise] = $this->seedClientCreditLine(80, 100);
        $teamId = (int) $user->current_team_id;

        Payment::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $enterprise->id,
            'invoice_id' => $invoice->id,
            'account_id' => $bank->id,
            'transaction_type' => 'income',
            'date' => '2026-08-20',
            'amount' => 80,
            'status' => 2,
            'type_id' => 1,
        ]);

        $history = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line->fresh(),
            $teamId,
            '',
            (int) $bank->id,
            persist: true,
            force: true,
        );

        $this->assertStringContainsString('cobro similar', (string) ($history['suggestion_reason'] ?? $history['interpretation'] ?? ''));

        $invoice->forceFill([
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_store_fx',
            'balance' => 80,
            'total_amount' => 80,
        ])->save();

        PaymentSync::query()->create([
            'team_id' => $teamId,
            'provider' => 'stripe',
            'external_id' => 'ch_store_1',
            'invoice_external_id' => 'in_store_fx',
            'status' => 'succeeded',
            'currency' => 'EUR',
            'amount_cents' => 8000,
            'amount_refunded_cents' => 0,
            'amount_net_cents' => 8000,
            'description' => 'Catapulta Editores',
            'charge_created_at' => '2026-09-21',
            'last_synced_at' => now(),
            'raw_payload' => [],
        ]);

        $provider = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line->fresh(),
            $teamId,
            '',
            (int) $bank->id,
            persist: true,
            force: true,
        );

        $this->assertSame((int) $invoice->id, (int) ($provider['suggested_invoice_id'] ?? 0));
        $this->assertStringContainsString('Stripe', (string) ($provider['suggestion_reason'] ?? ''));
    }

    /**
     * @return array{0: User, 1: PaymentAccount, 2: BankStatement, 3: BankStatementLine, 4: Invoice, 5: Enterprise}
     */
    private function seedClientCreditLine(float $lineAmount, float $invoiceBalance, int $invoiceCurrencyId = 978): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $user = $user->fresh();

        $bank = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'RURALVIA',
            'name' => 'Caja Rural',
            'currency_id' => 978,
            'status' => 1,
        ]);

        $statement = BankStatement::query()->create([
            'team_id' => $team->id,
            'payment_account_id' => $bank->id,
            'provider' => BankStatement::PROVIDER_UPLOAD,
            'period_year' => 2026,
            'period_month' => 9,
            'source' => BankStatement::SOURCE_UPLOAD,
            'original_filename' => 'movimientos.xlsx',
        ]);

        $line = BankStatementLine::query()->create([
            'bank_statement_id' => $statement->id,
            'payment_account_id' => $bank->id,
            'external_id' => 'store-1',
            'reference' => 'trf. catapulta editores',
            'description' => 'trf. catapulta editores',
            'occurred_at' => '2026-09-22',
            'amount' => $lineAmount,
            'currency' => 'EUR',
            'match_status' => 'statement_only',
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Catapulta Editores',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => $invoiceCurrencyId,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-STORE-001',
            'date' => '2026-09-20',
            'due_date' => '2026-10-20',
            'gross_amount' => $invoiceBalance,
            'discount' => 0,
            'total_amount' => $invoiceBalance,
            'balance' => $invoiceBalance,
            'status' => 2,
        ]);

        return [$user, $bank, $statement, $line, $invoice, $enterprise];
    }
}
