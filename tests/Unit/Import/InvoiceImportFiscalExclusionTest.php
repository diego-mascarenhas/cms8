<?php

namespace Tests\Unit\Import;

use App\Enums\InvoiceSourceProvider;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Team;
use App\Services\Fiscal\FiscalExportService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceImportFiscalExclusionTest extends TestCase
{
    use RefreshDatabase;

    public function test_imported_invoices_are_not_eligible_for_fiscal_export(): void
    {
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        config([
            'fiscal.enabled' => true,
            'fiscal.default_platform' => 'cuentica',
            'fiscal.export_on_status' => [2],
        ]);

        $team = Team::factory()->create();
        $enterprise = Enterprise::factory()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 2,
            'payment_type_id' => null,
            'invoice_type_id' => null,
            'creator_id' => null,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'IMP-1',
            'date' => now()->toDateString(),
            'gross_amount' => 100,
            'total_amount' => 100,
            'balance' => 0,
            'status' => 2,
            'currency_id' => 32,
            'source_provider' => InvoiceSourceProvider::IdoneoImport->value,
            'source_reference_id' => 'inv-fiscal-1',
        ]);

        $service = app(FiscalExportService::class);

        $this->assertFalse($service->isEligible($invoice));
        $this->assertNull($service->export($invoice));
    }
}
