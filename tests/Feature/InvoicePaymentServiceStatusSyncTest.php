<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use App\Services\Stripe\StripeSubscriptionService;
use App\Services\Stripe\TeamStripeSubscriptionServiceFactory;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Stripe\Subscription;
use Tests\TestCase;

class InvoicePaymentServiceStatusSyncTest extends TestCase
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
            PaymentTypeSeeder::class,
        ]);
    }

    public function test_registering_a_client_payment_reactivates_past_due_service(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $team->setSetting('stripe_secret', 'sk_test_fake');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Mix Cliente',
            'code' => 'cus_pay_sync',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $subscription = ServiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'type' => 'sell',
            'stripe_id' => 'sub_pay_sync_1',
            'customer_id' => 'cus_pay_sync',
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

        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'cash-ars',
            'name' => 'Efectivo',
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
            'number' => 'F-SYNC-1',
            'date' => now()->toDateString(),
            'due_date' => now()->subDay()->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => 1,
        ]);

        $payload = [
            'id' => 'sub_pay_sync_1',
            'status' => 'active',
            'customer' => 'cus_pay_sync',
            'collection_method' => 'send_invoice',
            'items' => [
                'data' => [[
                    'quantity' => 1,
                    'price' => [
                        'currency' => 'ars',
                        'unit_amount' => 10000,
                        'nickname' => 'Hosting',
                        'product' => [
                            'id' => 'prod_hosting',
                            'name' => 'Hosting',
                        ],
                    ],
                ]],
            ],
        ];

        $stripe = Mockery::mock(StripeSubscriptionService::class);
        $stripe->shouldReceive('retrieve')
            ->once()
            ->with('sub_pay_sync_1')
            ->andReturn(Subscription::constructFrom($payload));
        $stripe->shouldReceive('productName')->andReturn(null);

        $factory = Mockery::mock(TeamStripeSubscriptionServiceFactory::class);
        $factory->shouldReceive('make')->andReturn($stripe);
        $this->app->instance(TeamStripeSubscriptionServiceFactory::class, $factory);

        $this->actingAs($user)
            ->post(route('invoice.payments.store', $invoice), [
                'amount' => 100,
                'date' => now()->toDateString(),
                'account_id' => $account->id,
                'type_id' => 1,
            ])
            ->assertRedirect(route('invoice.show', $invoice->id))
            ->assertSessionHas('success');

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(4, (int) $service->fresh()->status);
        $this->assertSame(0.0, (float) $invoice->fresh()->balance);
    }
}
