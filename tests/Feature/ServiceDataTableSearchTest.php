<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Enterprise;
use App\Models\ExchangeRate;
use App\Models\Module;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ServiceDataTableSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->user = User::factory()->withPersonalTeam()->create();
        $team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $team->id])->save();
        $this->user->assignRole('admin');
    }

    public function test_service_datatable_loads_rows_without_search(): void
    {
        $team = $this->user->currentTeam;

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme Hosting Client',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $category = $this->createHostingCategory($team->id);

        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Visible active service',
            'data' => ['domain' => 'visible.example.test'],
            'currency_id' => 1,
            'price' => 19.99,
            'discount' => 0,
            'frequency' => 12,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->serviceDataTableUrl(''));

        $response->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $response->json('recordsTotal'));
        $this->assertNull($response->json('error'));
    }

    public function test_service_datatable_search_does_not_fail_on_virtual_columns(): void
    {
        $team = $this->user->currentTeam;

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme Hosting Client',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $category = $this->createHostingCategory($team->id);

        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Primary hosting service',
            'data' => [
                'domain' => 'unique-search-domain.test',
                'serviceName' => 'Managed Hosting',
            ],
            'currency_id' => 1,
            'price' => 49.99,
            'discount' => 0,
            'frequency' => 12,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->serviceDataTableUrl('test'));

        $response->assertOk();
        $response->assertJsonStructure([
            'draw',
            'recordsTotal',
            'recordsFiltered',
            'data',
        ]);
    }

    public function test_service_datatable_search_matches_description(): void
    {
        $team = $this->user->currentTeam;

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme Hosting Client',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $category = $this->createHostingCategory($team->id);

        $matchingService = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Servicio de correo corporativo premium',
            'data' => ['domain' => 'mail.example.test'],
            'currency_id' => 1,
            'price' => 29.99,
            'discount' => 0,
            'frequency' => 12,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Otro servicio sin coincidencia',
            'data' => ['domain' => 'other.example.test'],
            'currency_id' => 1,
            'price' => 9.99,
            'discount' => 0,
            'frequency' => 12,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->serviceDataTableUrl('correo corporativo'));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $this->assertSame((string) $matchingService->id, (string) $response->json('data.0.DT_RowId'));
    }

    public function test_service_index_renders_styled_filters_without_loading_every_service(): void
    {
        $page = $this->actingAs($this->user)->get(route('service-list'));

        $page->assertOk();
        $page->assertSee('service-filter-status', false);
        $page->assertSee('service-filter-subscription', false);
        $page->assertSee('Sin suscripción', false);
        $page->assertSee('select2({', false);
    }

    public function test_service_datatable_filters_services_without_a_subscription(): void
    {
        $team = $this->user->currentTeam;
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente con plan',
            'code' => 'cus_linked_service',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $category = $this->createHostingCategory($team->id);
        $sync = ServiceSync::query()->create([
            'stripe_id' => 'sub_linked_service',
            'team_id' => $team->id,
            'customer_id' => 'cus_linked_service',
            'status' => 'active',
            'plan_name' => 'Hosting Beginner',
        ]);

        $linked = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'subscription_id' => $sync->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Servicio con suscripción',
            'currency_id' => 1,
            'price' => 20,
            'discount' => 0,
            'frequency' => 1,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        $unlinked = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Servicio suelto',
            'currency_id' => 1,
            'price' => 10,
            'discount' => 0,
            'frequency' => 1,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => 4,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->serviceDataTableUrl('', ['subscription_filter' => 'unlinked']));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $row = $response->json('data.0');
        $this->assertSame((string) $unlinked->id, (string) ($row['DT_RowId'] ?? ''));
        $this->assertStringContainsString('Sin suscripción', (string) ($row['subscription'] ?? ''));
        $this->assertStringNotContainsString('Hosting Beginner', (string) ($row['subscription'] ?? ''));

        $linkedResponse = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->serviceDataTableUrl('', ['subscription_filter' => 'linked']));

        $linkedResponse->assertOk();
        $linkedRow = $linkedResponse->json('data.0');
        $this->assertSame((string) $linked->id, (string) ($linkedRow['DT_RowId'] ?? ''));
        $this->assertStringContainsString('Hosting Beginner', (string) ($linkedRow['subscription'] ?? ''));
        $this->assertStringContainsString(route('client.show', $enterprise->id), (string) ($linkedRow['action'] ?? ''));
        $this->assertStringNotContainsString(route('subscription.stripe-link-client', $sync), (string) ($linkedRow['action'] ?? ''));
        $this->assertStringContainsString(route('client.show', $enterprise->id), (string) ($row['action'] ?? ''));

        $this->actingAs($this->user)
            ->withoutHeader('X-Requested-With')
            ->withHeaders(['Accept' => 'text/html'])
            ->followingRedirects()
            ->get(route('subscription.stripe-link-client', $sync))
            ->assertOk()
            ->assertSee(__('stripe_subscription.link.errors.already_linked'), false)
            ->assertSee(route('client.show', $enterprise->id), false)
            ->assertSee($enterprise->name, false);
    }

    public function test_service_index_projects_an_annual_average_in_the_reporting_currency(): void
    {
        $team = $this->user->currentTeam;
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Proyección',
            'type_id' => 1,
            'status_id' => 1,
        ]);
        $category = $this->createHostingCategory($team->id);

        ExchangeRate::query()->create([
            'base_currency' => 'ARS',
            'target_currency' => 'EUR',
            'rate' => 0.001,
            'date' => now()->toDateString(),
            'fetched_at' => now(),
        ]);

        $this->makeProjectionService($enterprise->id, $category->id, 'sell', 978, 100, 1);
        $this->makeProjectionService($enterprise->id, $category->id, 'sell', 32, 120000, 12);
        $this->makeProjectionService($enterprise->id, $category->id, 'sell', 978, 1200, 12);
        $this->makeProjectionService($enterprise->id, $category->id, 'sell', null, 9999, 1);
        $this->makeProjectionService($enterprise->id, $category->id, 'buy', 978, 50, 1);
        $this->makeProjectionService($enterprise->id, $category->id, 'sell', 978, 10, 1, 3);

        $this->actingAs($this->user)
            ->get(route('service-list'))
            ->assertOk()
            ->assertSee('2.520', false)
            ->assertSee('600', false)
            ->assertSee('1.920', false)
            ->assertSee('text-nowrap">120<', false)
            ->assertSee('card h-100', false)
            ->assertSee('Promedio anual', false)
            ->assertDontSee('119.988', false);
    }

    private function makeProjectionService(int $enterpriseId, int $categoryId, string $operation, ?int $currencyId, float $price, int $frequency, int $status = 4): void
    {
        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterpriseId,
            'category_id' => $categoryId,
            'operation' => $operation,
            'description' => 'Proyección '.$operation.' '.$price,
            'currency_id' => $currencyId,
            'price' => $price,
            'discount' => 0,
            'frequency' => $frequency,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $this->user->id,
            'status' => $status,
        ]);
    }

    private function createHostingCategory(int $teamId): Category
    {
        $module = Module::query()->create([
            'name' => 'Services',
            'key' => 'services',
            'icon' => 'ti-briefcase',
            'description' => null,
            'is_core' => false,
            'status' => 1,
        ]);

        return Category::query()->create([
            'name' => 'Web Hosting',
            'module_id' => $module->id,
            'team_id' => $teamId,
            'description' => 'Hosting plans',
            'status' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function serviceDataTableUrl(string $searchValue, array $extra = []): string
    {
        $query = array_merge($this->serviceDataTableBaseQuery(), $extra);
        $query['search'] = ['value' => $searchValue, 'regex' => 'false'];

        return route('service-list').'?'.http_build_query($query);
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceDataTableBaseQuery(): array
    {
        $columns = [];
        foreach ($this->serviceDataTableColumnDefinitions() as $definition)
        {
            $columns[] = array_merge($definition, [
                'search' => ['value' => '', 'regex' => 'false'],
            ]);
        }

        return [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 8, 'dir' => 'asc']],
            'columns' => $columns,
            'status_filter' => '4',
        ];
    }

    /**
     * @return array<int, array{data: string, name: string, searchable: string, orderable: string}>
     */
    private function serviceDataTableColumnDefinitions(): array
    {
        return [
            ['data' => 'id', 'name' => 'id', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'metadata_search', 'name' => 'metadata_search', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'description', 'name' => 'description', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'operation_type', 'name' => 'operation_type', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'enterprise_id', 'name' => 'enterprise_id', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'category_id', 'name' => 'category_id', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'subscription', 'name' => 'subscription', 'searchable' => 'true', 'orderable' => 'false'],
            ['data' => 'calculated_price', 'name' => 'calculated_price', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'next_billing', 'name' => 'next_billing', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
        ];
    }
}
