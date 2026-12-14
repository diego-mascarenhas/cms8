<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceSync;
use App\Models\Module;
use App\Models\Service;
use App\Models\StripeSubscription;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SubscriptionServiceCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_admin_can_update_linked_service_category(): void
    {
        [$user, $team, $sync, $service, $category] = $this->createSubscriptionWithService();

        $otherCategory = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $category->module_id,
            'name' => 'VPS',
        ]);

        $this->actingAs($user)
            ->patchJson(route('subscription.stripe-service-category.update', $sync), [
                'category_id' => $otherCategory->id,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'service_id' => $service->id,
                'category_id' => $otherCategory->id,
                'category_name' => 'VPS',
            ]);

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'category_id' => $otherCategory->id,
        ]);
    }

    public function test_admin_can_clear_linked_service_category(): void
    {
        [$user, $team, $sync, $service] = $this->createSubscriptionWithService();

        $this->actingAs($user)
            ->patchJson(route('subscription.stripe-service-category.update', $sync), [
                'category_id' => null,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'category_id' => null,
            ]);

        $this->assertDatabaseHas('services', [
            'id' => $service->id,
            'category_id' => null,
        ]);
    }

    public function test_updating_service_category_copies_it_onto_invoice_items(): void
    {
        $this->seed(InvoiceTypeSeeder::class);
        [$user, $team, $sync, $service, $category] = $this->createSubscriptionWithService();

        $otherCategory = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $category->module_id,
            'name' => 'VPS',
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $service->enterprise_id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'STR-1',
            'date' => now()->toDateString(),
            'gross_amount' => 19.99,
            'total_amount' => 19.99,
            'balance' => 0,
            'status' => 2,
            'source_provider' => 'stripe',
            'source_reference_id' => 'in_sub_1',
        ]);

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_sub_1',
            'stripe_subscription_id' => $sync->stripe_id,
            'status' => 'paid',
            'currency' => 'eur',
            'total' => 19.99,
            'paid' => true,
        ]);

        $item = InvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'category_id' => null,
            'description' => 'Hosting',
            'quantity' => 1,
            'unit_price' => 19.99,
            'discount' => 0,
        ]);

        $this->actingAs($user)
            ->patchJson(route('subscription.stripe-service-category.update', $sync), [
                'category_id' => $otherCategory->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas('invoice_items', [
            'id' => $item->id,
            'category_id' => $otherCategory->id,
        ]);
    }

    public function test_admin_can_create_service_from_subscription(): void
    {
        [$user, $team, $sync, $category] = $this->createSubscriptionWithoutService();

        $this->actingAs($user)
            ->postJson(route('subscription.stripe-create-service', $sync), [
                'category_id' => $category->id,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'category_id' => $category->id,
                'category_name' => 'Hosting',
            ]);

        $this->assertDatabaseHas('services', [
            'subscription_id' => $sync->id,
            'category_id' => $category->id,
            'operation' => 'sell',
        ]);
    }

    public function test_create_service_requires_linked_client(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $this->createServicesModule();

        $sync = StripeSubscription::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_orphan_1',
            'customer_id' => 'cus_orphan_1',
            'customer_name' => 'Orphan Customer',
            'status' => 'active',
            'plan_name' => 'Hosting',
        ]);

        $this->actingAs($user)
            ->postJson(route('subscription.stripe-create-service', $sync), [
                'category_id' => null,
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_subscription_action_icons_keep_their_slot(): void
    {
        [$user, $team, $sync] = $this->createSubscriptionWithoutService();

        $orphan = StripeSubscription::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_unlinked_slot',
            'customer_id' => 'cus_unlinked_slot',
            'customer_name' => 'Cliente sin empresa',
            'status' => 'active',
            'plan_name' => 'Hosting',
        ]);

        $linked = $this->subscriptionAction($user, 'Acme SL');
        $this->assertSame(3, substr_count($linked, 'width:1.25rem'));
        $this->assertLessThan(strpos($linked, 'ti-building'), strpos($linked, 'ti-plus'));
        $this->assertStringContainsString(route('client.show', Enterprise::query()->where('code', 'cus_test_123')->value('id')), $linked);

        $unlinked = $this->subscriptionAction($user, 'Cliente sin empresa');
        $this->assertSame(3, substr_count($unlinked, 'width:1.25rem'));
        $this->assertMatchesRegularExpression('/width:1\\.25rem"><\\/span>.*ti-link/s', $unlinked);
        $this->assertStringContainsString(route('subscription.stripe-link-client', $orphan), $unlinked);
        $this->assertStringNotContainsString('ti-plus', $unlinked);
        $this->assertStringNotContainsString('ti-eye', $unlinked);

        $this->assertNotSame($sync->id, $orphan->id);
    }

    public function test_subscription_index_includes_category_modal_for_admin(): void
    {
        [$user] = $this->createSubscriptionWithoutService();

        $this->actingAs($user)
            ->get(route('subscription.index'))
            ->assertOk()
            ->assertSee('lineCategoryModal', false)
            ->assertSee('"pageLength":25', false)
            ->assertSee('"processing":true', false);
    }

    private function subscriptionAction(User $user, string $search): string
    {
        $columns = [];
        foreach (['id', 'customer_name', 'plan_name', 'service_category', 'status', 'current_period_end', 'amount_total', 'enterprise_contact_search', 'action'] as $name)
        {
            $columns[] = [
                'data' => $name,
                'name' => $name,
                'searchable' => 'true',
                'orderable' => 'true',
                'search' => ['value' => '', 'regex' => 'false'],
            ];
        }

        $response = $this->actingAs($user)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => 'application/json',
            ])
            ->get(route('subscription.index').'?'.http_build_query([
                'draw' => 1,
                'start' => 0,
                'length' => 25,
                'search' => ['value' => $search, 'regex' => 'false'],
                'order' => [['column' => 1, 'dir' => 'asc']],
                'columns' => $columns,
            ]));

        $response->assertOk();
        $row = $response->json('data.0');
        $this->assertIsArray($row);

        return (string) ($row['action'] ?? '');
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: StripeSubscription, 3: Service, 4: Category}
     */
    private function createSubscriptionWithService(): array
    {
        [$user, $team, $sync, $category, $enterprise] = $this->createSubscriptionWithoutService();

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $sync->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Hosting Enthusiast',
            'data' => [],
            'currency_id' => 1,
            'price' => 19.99,
            'discount' => 0,
            'frequency' => 1,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $user->id,
            'status' => 4,
        ]);

        return [$user, $team, $sync, $service, $category];
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: StripeSubscription, 3: Category, 4: Enterprise}
     */
    private function createSubscriptionWithoutService(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $module = $this->createServicesModule();

        $category = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Hosting',
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'code' => 'cus_test_123',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $sync = StripeSubscription::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'stripe_id' => 'sub_test_123',
            'customer_id' => 'cus_test_123',
            'customer_name' => 'Acme SL',
            'status' => 'active',
            'plan_name' => 'Hosting Enthusiast',
            'price_currency' => 'eur',
            'amount_total' => 19.99,
            'current_period_end' => now()->addMonth(),
        ]);

        return [$user, $team, $sync, $category, $enterprise];
    }

    private function createServicesModule(): Module
    {
        return Module::query()->firstOrCreate(
            ['key' => 'services'],
            [
                'name' => 'Services',
                'icon' => 'ti-server',
                'description' => null,
                'is_core' => false,
                'status' => 1,
            ],
        );
    }
}
