<?php

namespace Tests\Feature;

use App\Jobs\ProcessStripeInvoiceWebhookJob;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Payment;
use App\Models\Team;
use App\Services\Billing\StripeInvoiceWebhookSyncService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StripeInvoiceWebhookSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            PaymentTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_webhook_job_imports_paid_invoice_and_creates_payment(): void
    {
        $team = Team::factory()->create();
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Webhook Client',
            'code' => 'cus_webhook123',
        ]);

        $payload = [
            'id' => 'in_webhook_paid_001',
            'number' => '0005-0700',
            'status' => 'paid',
            'currency' => 'eur',
            'amount_due' => 7500,
            'amount_paid' => 7500,
            'amount_remaining' => 0,
            'total' => 7500,
            'paid' => true,
            'created' => strtotime('2026-04-01 10:00:00'),
            'due_date' => strtotime('2026-04-15 23:59:59'),
            'customer' => 'cus_webhook123',
            'status_transitions' => ['paid_at' => strtotime('2026-04-05 14:30:00')],
        ];

        $job = new ProcessStripeInvoiceWebhookJob($payload, 'invoice.paid');
        $job->handle(app(StripeInvoiceWebhookSyncService::class));

        $invoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'in_webhook_paid_001')
            ->first();

        $this->assertNotNull($invoice);
        $this->assertSame($enterprise->id, $invoice->enterprise_id);
        $this->assertSame(0.0, (float) $invoice->balance);
        $this->assertSame(2, (int) $invoice->status);

        $payment = Payment::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('source_reference_id', 'stripe-invoice:in_webhook_paid_001')
            ->first();

        $this->assertNotNull($payment);
        $this->assertSame($invoice->id, $payment->invoice_id);
        $this->assertSame(75.0, (float) $payment->amount);
    }

    public function test_invoice_paid_webhook_dispatches_sync_job(): void
    {
        Queue::fake();

        $payload = [
            'data' => [
                'object' => [
                    'id' => 'in_dispatch_test',
                    'status' => 'paid',
                    'paid' => true,
                    'customer' => 'cus_any',
                ],
            ],
        ];

        $controller = app(\App\Http\Controllers\StripeWebhookController::class);
        $controller->handleInvoicePaid($payload);

        Queue::assertPushed(ProcessStripeInvoiceWebhookJob::class, function (ProcessStripeInvoiceWebhookJob $job): bool
        {
            return $job->eventType === 'invoice.paid'
                && ($job->invoicePayload['id'] ?? null) === 'in_dispatch_test';
        });
    }

    public function test_invoice_created_and_finalized_webhooks_dispatch_sync_job(): void
    {
        Queue::fake();

        $payload = [
            'data' => [
                'object' => [
                    'id' => 'in_open_today',
                    'status' => 'open',
                    'paid' => false,
                    'customer' => 'cus_any',
                ],
            ],
        ];

        $controller = app(\App\Http\Controllers\StripeWebhookController::class);
        $controller->handleInvoiceCreated($payload);
        $controller->handleInvoiceFinalized($payload);
        $controller->handleInvoiceUpdated($payload);

        Queue::assertPushed(ProcessStripeInvoiceWebhookJob::class, 3);
        Queue::assertPushed(ProcessStripeInvoiceWebhookJob::class, function (ProcessStripeInvoiceWebhookJob $job): bool
        {
            return in_array($job->eventType, ['invoice.created', 'invoice.finalized', 'invoice.updated'], true)
                && ($job->invoicePayload['id'] ?? null) === 'in_open_today';
        });
    }

    public function test_webhook_imports_invoice_on_seller_team_when_customer_also_has_a_saas_team(): void
    {
        $sellerTeam = Team::factory()->create(['name' => 'Seller Team']);
        $customerTeam = Team::factory()->create([
            'name' => 'Customer SaaS Team',
            'stripe_id' => 'cus_dual_identity',
        ]);
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $sellerTeam->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Customer Co',
            'code' => 'cus_dual_identity',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $customerTeam->id,
            'provider' => 'stripe',
            'external_id' => 'in_dual_identity_001',
            'customer_id' => 'cus_dual_identity',
            'number' => '0005-1369',
            'status' => 'open',
            'currency' => 'ars',
            'amount_due' => 1226763,
            'amount_remaining' => 1226763,
            'total' => 1226763,
            'paid' => false,
        ]);

        $payload = [
            'id' => 'in_dual_identity_001',
            'number' => '0005-1369',
            'status' => 'open',
            'currency' => 'ars',
            'amount_due' => 122676300,
            'amount_paid' => 0,
            'amount_remaining' => 122676300,
            'total' => 122676300,
            'paid' => false,
            'created' => strtotime('2026-12-17 13:12:10'),
            'due_date' => strtotime('2026-12-23 22:59:59'),
            'customer' => 'cus_dual_identity',
        ];

        $job = new ProcessStripeInvoiceWebhookJob($payload, 'invoice.finalized');
        $job->handle(app(StripeInvoiceWebhookSyncService::class));

        $invoice = Invoice::withoutGlobalScopes()
            ->where('source_reference_id', 'in_dual_identity_001')
            ->first();

        $this->assertNotNull($invoice);
        $this->assertSame($sellerTeam->id, (int) $invoice->team_id);
        $this->assertSame($enterprise->id, (int) $invoice->enterprise_id);
        $this->assertSame('0005-1369', $invoice->number);
        $this->assertEquals(1226763.0, (float) $invoice->balance);

        $this->assertTrue(
            InvoiceSync::query()
                ->where('team_id', $sellerTeam->id)
                ->where('external_id', 'in_dual_identity_001')
                ->exists(),
        );
        $this->assertNull(
            Invoice::withoutGlobalScopes()
                ->where('team_id', $customerTeam->id)
                ->where('source_reference_id', 'in_dual_identity_001')
                ->first(),
        );
    }

    public function test_webhook_falls_back_to_saas_team_when_no_seller_enterprise_exists(): void
    {
        $customerTeam = Team::factory()->create([
            'name' => 'Unlinked SaaS Team',
            'stripe_id' => 'cus_saas_only',
        ]);

        $payload = [
            'id' => 'in_saas_only_001',
            'number' => '0005-2000',
            'status' => 'open',
            'currency' => 'eur',
            'amount_due' => 5000,
            'amount_paid' => 0,
            'amount_remaining' => 5000,
            'total' => 5000,
            'paid' => false,
            'created' => strtotime('2026-12-01 10:00:00'),
            'customer' => 'cus_saas_only',
        ];

        $synced = app(StripeInvoiceWebhookSyncService::class)->syncFromPayload($payload);

        $this->assertFalse($synced);
        $this->assertTrue(
            InvoiceSync::query()
                ->where('team_id', $customerTeam->id)
                ->where('external_id', 'in_saas_only_001')
                ->exists(),
        );
        $this->assertNull(
            Invoice::withoutGlobalScopes()
                ->where('source_reference_id', 'in_saas_only_001')
                ->first(),
        );
    }
}
