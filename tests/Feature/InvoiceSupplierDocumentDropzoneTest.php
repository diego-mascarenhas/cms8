<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\ManualInvoiceDocumentService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceSupplierDocumentDropzoneTest extends TestCase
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
            CurrencySeeder::class,
        ]);
    }

    public function test_invoice_show_renders_a_drop_zone_for_the_supplier_document(): void
    {
        [$user, $invoice] = $this->makeSellInvoice();

        $this->actingAs($user)
            ->get(route('invoice.show', $invoice->id))
            ->assertOk()
            ->assertSee('id="invoice-document-drop-zone"', false)
            ->assertSee('id="invoice_document_file"', false)
            ->assertSee(__('Drop a file or click to upload'), false)
            ->assertDontSee('name="document_file" class="form-control mb-2', false)
            ->assertDontSee(__('Save document'), false);
    }

    public function test_supplier_document_can_still_be_uploaded_from_invoice_show(): void
    {
        Storage::fake('public');

        [$user, $invoice] = $this->makeSellInvoice();

        $this->actingAs($user)
            ->post(route('invoice.document.store', $invoice), [
                'document_file' => UploadedFile::fake()->create('comprobante.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect(route('invoice.show', $invoice->id));

        $invoice->refresh();
        $storedPath = app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice);

        $this->assertNotSame('', (string) $storedPath);
        Storage::disk('public')->assertExists((string) $storedPath);
    }

    /**
     * @return array{0: User, 1: Invoice}
     */
    private function makeSellInvoice(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-DROP-1',
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
            'source_provider' => 'manual',
        ]);

        return [$user, $invoice];
    }
}
