<?php

namespace Tests\Feature\Api;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceSync;
use App\Models\User;
use App\Services\Billing\StripeInvoiceDraftDiscardService;
use App\Services\Billing\StripeInvoiceDraftFinalizeService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Stripe\Invoice as StripeInvoice;
use Stripe\StripeClient;
use Tests\TestCase;

class InvoiceDraftActionsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_invoice_show_includes_detail_lines_and_draft_actions(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice();

        InvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'description' => 'Almacenamiento · 24 de noviembre al 23 de diciembre 2026 · 11,7 MB',
            'quantity' => 1,
            'unit_price' => 0.23,
            'discount' => 0,
        ]);

        $token = $user->createToken('invoice-detail')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/invoices/'.$invoice->id)
            ->assertOk()
            ->assertJsonPath('data.number', 'STR-YNUBF5SW')
            ->assertJsonPath('data.status_label', 'Borrador')
            ->assertJsonPath('data.can_finalize_draft', true)
            ->assertJsonPath('data.can_discard_draft', true)
            ->assertJsonPath('data.line_items.0.description', 'Almacenamiento · 24 de noviembre al 23 de diciembre 2026 · 11,7 MB')
            ->assertJsonPath('data.enterprise.name', 'Respuestos AV')
            ->assertJsonPath('data.bill_to.name', 'Respuestos AV');
    }

    public function test_api_can_finalize_a_stripe_draft(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_api_finalize');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_api_finalize',
            'status' => 'draft',
            'raw_payload' => ['id' => 'in_api_finalize', 'status' => 'draft'],
        ]);

        $draft = StripeInvoice::constructFrom([
            'id' => 'in_api_finalize',
            'object' => 'invoice',
            'status' => 'draft',
            'currency' => 'usd',
            'total' => 10000,
            'subtotal' => 10000,
            'amount_due' => 10000,
            'amount_remaining' => 10000,
            'created' => now()->timestamp,
        ]);
        $open = StripeInvoice::constructFrom([
            'id' => 'in_api_finalize',
            'object' => 'invoice',
            'status' => 'open',
            'number' => 'STR-API-001',
            'currency' => 'usd',
            'total' => 10000,
            'subtotal' => 10000,
            'amount_due' => 10000,
            'amount_remaining' => 10000,
            'created' => now()->timestamp,
        ]);
        $paid = StripeInvoice::constructFrom([
            'id' => 'in_api_finalize',
            'object' => 'invoice',
            'status' => 'paid',
            'paid' => true,
            'number' => 'STR-API-001',
            'currency' => 'usd',
            'total' => 10000,
            'subtotal' => 10000,
            'amount_due' => 0,
            'amount_paid' => 10000,
            'amount_remaining' => 0,
            'created' => now()->timestamp,
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('retrieve')->once()->andReturn($draft);
        $invoicesApi->shouldReceive('finalizeInvoice')->once()->with('in_api_finalize')->andReturn($open);
        $invoicesApi->shouldReceive('pay')->once()->with('in_api_finalize')->andReturn($paid);

        $this->bindFinalizeService($this->stripeClient($invoicesApi));

        $token = $user->createToken('invoice-finalize')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/invoices/'.$invoice->id.'/finalize-draft')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.number', 'STR-API-001')
            ->assertJsonPath('data.can_finalize_draft', false);

        $this->assertSame(2, (int) $invoice->fresh()->status);
    }

    public function test_api_can_discard_a_stripe_draft(): void
    {
        [$user, $invoice] = $this->createOwnerWithDraftInvoice('in_api_discard');
        $team = $user->currentTeam;
        $team->setSetting('stripe_secret', 'sk_test_example', [
            'type' => 'string',
            'group' => 'stripe',
            'is_encrypted' => false,
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_api_discard',
            'raw_payload' => ['status' => 'draft'],
        ]);

        $invoicesApi = Mockery::mock();
        $invoicesApi->shouldReceive('delete')
            ->once()
            ->with('in_api_discard')
            ->andReturn((object) ['id' => 'in_api_discard', 'deleted' => true]);

        $this->app->instance(
            StripeInvoiceDraftDiscardService::class,
            Mockery::mock(StripeInvoiceDraftDiscardService::class, [
                app(\App\Services\Billing\TeamUsageInvoiceStripeGateway::class),
            ])->makePartial()->shouldAllowMockingProtectedMethods(),
        );
        app(StripeInvoiceDraftDiscardService::class)
            ->shouldReceive('makeClient')
            ->once()
            ->andReturn($this->stripeClient($invoicesApi));

        $token = $user->createToken('invoice-discard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/invoices/'.$invoice->id.'/discard-draft')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
    }

    private function stripeClient(object $invoicesApi): StripeClient
    {
        $client = Mockery::mock(StripeClient::class)->makePartial();
        $client->shouldReceive('getService')->with('invoices')->andReturn($invoicesApi);

        return $client;
    }

    private function bindFinalizeService(StripeClient $client): void
    {
        $this->app->instance(
            StripeInvoiceDraftFinalizeService::class,
            Mockery::mock(StripeInvoiceDraftFinalizeService::class, [
                app(\App\Services\Billing\StripeInvoiceDraftDiscardService::class),
                app(\App\Services\Billing\StripeInvoiceSyncUpserter::class),
                app(\App\Services\Billing\StripeInvoiceCoreImportService::class),
            ])->makePartial()->shouldAllowMockingProtectedMethods(),
        );

        app(StripeInvoiceDraftFinalizeService::class)
            ->shouldReceive('makeClient')
            ->once()
            ->andReturn($client);
    }

    /**
     * @return array{0: User, 1: Invoice}
     */
    private function createOwnerWithDraftInvoice(string $stripeId = 'in_api_draft_show'): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Respuestos AV',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'STR-YNUBF5SW',
            'date' => '2026-12-27',
            'due_date' => '2026-12-27',
            'gross_amount' => 100.97,
            'discount' => 0,
            'total_amount' => 100.97,
            'balance' => 100.97,
            'status' => 9,
            'source_provider' => 'stripe',
            'source_reference_id' => $stripeId,
        ]);

        return [$user, $invoice];
    }
}
