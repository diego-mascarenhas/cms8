<?php

namespace Tests\Unit\Services\Billing;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Services\Billing\InvoiceCreditNoteSettlementService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceCreditNoteSettlementServiceTest extends TestCase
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
    }

    public function test_full_credit_note_marks_overdue_invoice_as_bonificada(): void
    {
        [$original] = $this->makeCreditedPair(
            originalBalance: 24,
            originalStatus: 1,
            creditTotal: 24,
            dueDate: '2026-12-02',
        );

        $settled = app(InvoiceCreditNoteSettlementService::class)->settleOriginal($original);

        $this->assertSame(6, (int) $settled->status);
        $this->assertSame(0.0, (float) $settled->balance);
        $this->assertSame('0005-1293', $settled->number);
        $this->assertSame(24.0, (float) $settled->total_amount);
        $this->assertFalse($settled->isOverdue());
        $this->assertSame('Bonificada (Nota de Crédito)', $settled->status_label);
        $this->assertFalse($settled->isCreditNote());
    }

    public function test_partial_credit_note_reduces_unpaid_balance_without_closing_invoice(): void
    {
        [$original] = $this->makeCreditedPair(
            originalBalance: 24,
            originalStatus: 1,
            creditTotal: 10,
            dueDate: '2026-12-20',
        );

        $settled = app(InvoiceCreditNoteSettlementService::class)->settleOriginal($original);

        $this->assertSame(1, (int) $settled->status);
        $this->assertSame(14.0, (float) $settled->balance);
        $this->assertSame(24.0, (float) $settled->total_amount);
    }

    public function test_settle_existing_updates_already_imported_credit_notes(): void
    {
        [$original] = $this->makeCreditedPair(
            originalBalance: 24,
            originalStatus: 1,
            creditTotal: 24,
            dueDate: '2026-12-02',
        );

        $stats = app(InvoiceCreditNoteSettlementService::class)->settleExisting();

        $original->refresh();
        $this->assertSame(1, $stats['matched']);
        $this->assertSame(1, $stats['updated']);
        $this->assertSame(6, (int) $original->status);
        $this->assertSame(0.0, (float) $original->balance);
    }

    /**
     * @return array{0: Invoice, 1: Invoice}
     */
    private function makeCreditedPair(
        float $originalBalance,
        int $originalStatus,
        float $creditTotal,
        string $dueDate,
    ): array {
        $team = Team::factory()->create();
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Cliente ES',
            'country' => 'ES',
        ]);

        $original = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => '0005-1293',
            'date' => '2026-11-22',
            'due_date' => $dueDate,
            'gross_amount' => 24,
            'total_amount' => 24,
            'balance' => $originalBalance,
            'status' => $originalStatus,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_original_1293',
        ]);

        $creditNote = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 2,
            'operation' => 'sell',
            'number' => 'CN-0005-0036',
            'date' => '2026-12-11',
            'gross_amount' => $creditTotal,
            'total_amount' => $creditTotal,
            'balance' => 0,
            'status' => 4,
            'source_provider' => 'stripe',
            'source_reference_id' => 'cn_original_1293',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'cn_original_1293',
            'number' => 'CN-STRIPE-36',
            'status' => 'issued',
            'currency' => 'eur',
            'paid' => true,
            'raw_payload' => [
                'id' => 'cn_original_1293',
                'invoice' => 'in_original_1293',
            ],
        ]);

        return [$original, $creditNote];
    }
}
