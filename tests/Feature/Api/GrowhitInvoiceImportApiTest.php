<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessInvoiceImportItem;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\Invoice;
use App\Models\InvoiceImport;
use App\Models\InvoiceImportItem;
use App\Models\TeamSnapshot;
use App\Models\User;
use App\Services\ExpenseDocumentDetectionService;
use App\Services\Finance\InvoiceSummaryService;
use App\Services\Finance\ManualInvoiceDocumentService;
use App\Services\InvoiceImportService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitInvoiceImportApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
    }

    private function manager(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');
        $this->withToken($user->createToken('game-test')->plainTextToken);

        return $user;
    }

    private function scope(User $user): string
    {
        return 'gameUser='.$user->id.'&gameTeam='.$user->current_team_id;
    }

    public function test_queues_bulk_invoice_files_for_background_processing(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = $this->manager();
        EnterpriseDepartment::query()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Administración',
            'color' => '#5ee7ba',
        ]);

        $response = $this->post('/api/growhit-game/operations/invoices/import?'.$this->scope($user), [
            'teamId' => $user->current_team_id,
            'userId' => $user->id,
            'confirmed' => 1,
            'files' => [
                UploadedFile::fake()->create('factura-a.pdf', 120, 'application/pdf'),
                UploadedFile::fake()->image('ticket.jpg'),
            ],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('import.total', 2)
            ->assertJsonPath('import.status', InvoiceImport::STATUS_PROCESSING);

        $this->assertDatabaseCount('invoice_imports', 1);
        $this->assertDatabaseCount('invoice_import_items', 2);
        $import = InvoiceImport::query()->findOrFail($response->json('import.id'));
        foreach ($import->items as $item)
        {
            $this->assertStringStartsWith("invoice-imports/{$user->current_team_id}/{$import->id}/", $item->path);
            Storage::disk('local')->assertExists($item->path);
        }
        Queue::assertPushed(ProcessInvoiceImportItem::class, 2);

        $this->getJson('/api/growhit-game/operations/invoices/import?'.$this->scope($user).'&importId='.$response->json('import.id'))
            ->assertOk()
            ->assertJsonPath('import.total', 2);
    }

    public function test_invoice_import_does_not_route_to_a_disabled_department(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create(['name' => 'Administración', 'color' => '#5ee7ba']);
        EnterpriseDepartment::query()->create(['name' => 'Marketing', 'color' => '#ff8bb2']);
        $scope = ['teamId' => $user->current_team_id, 'userId' => $user->id, 'confirmed' => true];
        $this->postJson('/api/growhit-game/departments', $scope + ['departmentId' => $department->id, 'enabled' => false])->assertOk();
        $url = '/api/growhit-game/operations/invoices/import?'.$this->scope($user);
        $data = $scope + ['files' => [UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf')]];
        $this->post($url, $data + ['departmentId' => $department->id], ['Accept' => 'application/json'])->assertNotFound();
        $this->post($url, $data, ['Accept' => 'application/json'])->assertCreated();
        $this->assertNull(InvoiceImport::query()->sole()->department_id);
    }

    public function test_manual_draft_create_uses_status_nine(): void
    {
        $user = $this->manager();
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $user->current_team_id,
            'type_id' => 2,
            'status_id' => 2,
            'name' => 'Proveedor Demo',
            'country' => 'ES',
        ]);

        $result = app(ManualInvoiceDocumentService::class)->store([
            'document_type' => 'invoice',
            'enterprise_id' => $enterprise->id,
            'date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'document_number' => 'DRAFT-1',
            'lines' => [[
                'concept' => 'Servicio',
                'base_amount' => 100,
                'vat_percent' => 21,
                'retention_percent' => 0,
                'allocation_percent' => 100,
            ]],
            'payments' => [],
            'submit_action' => 'draft',
        ], (int) $user->current_team_id, null, 'buy');

        $this->assertTrue($result['is_draft']);
        $this->assertSame(InvoiceSummaryService::DRAFT_STATUS, (int) $result['invoice']->status);
    }

    public function test_process_item_creates_ready_draft_and_department_alert(): void
    {
        Storage::fake('local');
        $user = $this->manager();
        $department = EnterpriseDepartment::query()->create([
            'team_id' => $user->current_team_id,
            'name' => 'Administración',
            'color' => '#5ee7ba',
        ]);
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $user->current_team_id,
            'type_id' => 2,
            'status_id' => 2,
            'name' => 'Proveedor Demo',
            'country' => 'ES',
        ]);

        $this->mock(ExpenseDocumentDetectionService::class, function ($mock) use ($enterprise)
        {
            $mock->shouldReceive('detectFromUploadedFile')->once()->andReturn([
                'enterprise_id' => $enterprise->id,
                'enterprise_name' => $enterprise->name,
                'document_number' => 'F-100',
                'date' => '2026-12-01',
                'due_date' => '2026-12-15',
                'currency_id' => null,
                'payment_amount' => 121,
                'is_paid' => false,
                'lines' => [[
                    'concept' => 'Hosting',
                    'base_amount' => 100,
                    'vat_percent' => 21,
                    'retention_percent' => 0,
                    'allocation_percent' => 100,
                ]],
            ]);
        });

        $path = 'invoice-imports/'.$user->current_team_id.'/1/demo.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 demo');

        $import = InvoiceImport::query()->create([
            'team_id' => $user->current_team_id,
            'user_id' => $user->id,
            'department_id' => $department->id,
            'status' => InvoiceImport::STATUS_PROCESSING,
            'total' => 1,
        ]);
        $item = InvoiceImportItem::query()->create([
            'import_id' => $import->id,
            'team_id' => $user->current_team_id,
            'original_name' => 'demo.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => 12,
            'status' => InvoiceImportItem::STATUS_QUEUED,
        ]);

        app(InvoiceImportService::class)->processItem($item);

        $item->refresh();
        $import->refresh();
        $this->assertSame(InvoiceImportItem::STATUS_READY, $item->status);
        $this->assertNotNull($item->invoice_id);
        $this->assertSame(InvoiceSummaryService::DRAFT_STATUS, (int) Invoice::query()->findOrFail($item->invoice_id)->status);
        $this->assertSame(InvoiceImport::STATUS_DONE, $import->status);
        $this->assertSame(1, $import->ready);
        $this->assertDatabaseHas('team_snapshots', [
            'team_id' => $user->current_team_id,
            'type' => TeamSnapshot::TYPE_GROWHIT_AGENT,
            'key' => (string) $department->id,
        ]);
    }
}
