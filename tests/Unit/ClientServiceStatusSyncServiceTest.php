<?php

namespace Tests\Unit;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\Team;
use App\Services\Billing\ClientServiceStatusSyncService;
use App\Services\Stripe\StripeSubscriptionService;
use App\Services\Stripe\TeamStripeSubscriptionServiceFactory;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Stripe\Subscription;
use Tests\TestCase;

class ClientServiceStatusSyncServiceTest extends TestCase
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

    public function test_refreshes_past_due_subscription_and_reactivates_linked_service(): void
    {
        $team = Team::factory()->create();
        $team->setSetting('stripe_secret', 'sk_test_fake');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente vencido',
            'code' => 'cus_reactivate',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $subscription = ServiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'type' => 'sell',
            'stripe_id' => 'sub_reactivate_1',
            'customer_id' => 'cus_reactivate',
            'status' => 'past_due',
            'plan_name' => 'Hosting',
            'plan_interval' => 'month',
            'price_currency' => 'ars',
            'amount_total' => 15918.88,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $subscription->id,
            'operation' => 'sell',
            'description' => 'Hosting MIX',
            'data' => [],
            'currency_id' => 32,
            'price' => 15918.88,
            'discount' => 0,
            'frequency' => 1,
            'status' => 2,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-REACT-1',
            'date' => now()->toDateString(),
            'gross_amount' => 15918.88,
            'discount' => 0,
            'total_amount' => 15918.88,
            'balance' => 0,
            'status' => 2,
        ]);

        $payload = $this->subscriptionPayload('sub_reactivate_1', 'cus_reactivate', 'active');
        $stripe = Mockery::mock(StripeSubscriptionService::class);
        $stripe->shouldReceive('retrieve')
            ->once()
            ->with('sub_reactivate_1')
            ->andReturn(Subscription::constructFrom($payload));
        $stripe->shouldReceive('productName')->andReturn(null);

        $factory = Mockery::mock(TeamStripeSubscriptionServiceFactory::class);
        $factory->shouldReceive('make')->once()->andReturn($stripe);
        $this->app->instance(TeamStripeSubscriptionServiceFactory::class, $factory);

        app(ClientServiceStatusSyncService::class)->refreshForInvoice($invoice);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(4, (int) $service->fresh()->status);
    }

    public function test_keeps_past_due_when_stripe_still_reports_past_due(): void
    {
        $team = Team::factory()->create();
        $team->setSetting('stripe_secret', 'sk_test_fake');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente parcial',
            'code' => 'cus_partial',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $subscription = ServiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'type' => 'sell',
            'stripe_id' => 'sub_partial_1',
            'customer_id' => 'cus_partial',
            'status' => 'past_due',
            'plan_name' => 'Hosting',
            'plan_interval' => 'month',
            'price_currency' => 'ars',
            'amount_total' => 100,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $subscription->id,
            'operation' => 'sell',
            'description' => 'Hosting',
            'data' => [],
            'currency_id' => 32,
            'price' => 100,
            'discount' => 0,
            'frequency' => 1,
            'status' => 2,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'F-PARTIAL-1',
            'date' => now()->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 40,
            'status' => 1,
        ]);

        $payload = $this->subscriptionPayload('sub_partial_1', 'cus_partial', 'past_due');
        $stripe = Mockery::mock(StripeSubscriptionService::class);
        $stripe->shouldReceive('retrieve')->once()->andReturn(Subscription::constructFrom($payload));
        $stripe->shouldReceive('productName')->andReturn(null);

        $factory = Mockery::mock(TeamStripeSubscriptionServiceFactory::class);
        $factory->shouldReceive('make')->once()->andReturn($stripe);
        $this->app->instance(TeamStripeSubscriptionServiceFactory::class, $factory);

        app(ClientServiceStatusSyncService::class)->refreshForInvoice($invoice);

        $this->assertSame('past_due', $subscription->fresh()->status);
        $this->assertSame(2, (int) $service->fresh()->status);
    }

    public function test_skips_buy_invoices(): void
    {
        $team = Team::factory()->create();
        $team->setSetting('stripe_secret', 'sk_test_fake');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Proveedor',
            'code' => 'cus_buy',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 32,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => 'C-1',
            'date' => now()->toDateString(),
            'gross_amount' => 10,
            'discount' => 0,
            'total_amount' => 10,
            'balance' => 0,
            'status' => 2,
        ]);

        $factory = Mockery::mock(TeamStripeSubscriptionServiceFactory::class);
        $factory->shouldReceive('make')->never();
        $this->app->instance(TeamStripeSubscriptionServiceFactory::class, $factory);

        app(ClientServiceStatusSyncService::class)->refreshForInvoice($invoice);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionPayload(string $subscriptionId, string $customerId, string $status): array
    {
        return [
            'id' => $subscriptionId,
            'status' => $status,
            'customer' => $customerId,
            'collection_method' => 'send_invoice',
            'current_period_end' => now()->addMonth()->timestamp,
            'items' => [
                'data' => [[
                    'quantity' => 1,
                    'price' => [
                        'currency' => 'ars',
                        'unit_amount' => 1591888,
                        'nickname' => 'Hosting',
                        'product' => [
                            'id' => 'prod_hosting',
                            'name' => 'Hosting',
                        ],
                    ],
                ]],
            ],
            'latest_invoice' => [
                'id' => 'in_reactivate_1',
                'customer' => $customerId,
                'status' => $status === 'active' ? 'paid' : 'open',
                'currency' => 'ars',
                'amount_due' => 1591888,
                'amount_paid' => $status === 'active' ? 1591888 : 0,
                'amount_remaining' => $status === 'active' ? 0 : 1591888,
                'total' => 1591888,
                'paid' => $status === 'active',
                'created' => now()->timestamp,
            ],
        ];
    }
}
