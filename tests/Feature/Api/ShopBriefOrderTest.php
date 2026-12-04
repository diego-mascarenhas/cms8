<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateShopBriefOrderJob;
use App\Models\Contact;
use App\Models\ContactStatus;
use App\Models\Module;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductNameAlias;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AssistantToolsService;
use App\Services\EstimatorProductQuoteService;
use App\Services\ProductNameTranslator;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopBriefOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    public function test_a_pasted_list_becomes_a_shop_order(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'ASPARAGUS GREEN FRESH',
            'code' => '000107',
            'price' => 272,
            'cost' => null,
            'markup_percent' => null,
            'status' => false,
            'catalog_status' => \App\Enums\ProductCatalogStatus::Draft,
        ]);

        $this->partialMock(EstimatorProductQuoteService::class, function ($mock): void
        {
            $mock->shouldReceive('quote')->once()->andReturnUsing(function (string $brief, $team): array
            {
                return (new EstimatorProductQuoteService(app(ProductNameTranslator::class)))->present($team, [
                    'title' => 'Pedido',
                    'summary' => 'Tres espárragos.',
                    'lines' => [
                        [
                            'name' => 'Espárragos verdes frescos',
                            'code' => 'ASPARAGUS GREEN FRESH',
                            'quantity' => 3,
                            'unit' => 'u',
                            'detail' => '',
                        ],
                        [
                            'name' => 'PLUM FRESH',
                            'code' => '',
                            'quantity' => 1,
                            'unit' => 'u',
                            'detail' => '',
                        ],
                    ],
                ], $brief);
            });
        });

        $contact = $this->contactFor($user, $team);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/from-brief', [
                'brief' => '3 ASPARAGUS GREEN FRESH y PLUM FRESH',
                'contact_id' => $contact->id,
            ]);

        $response->assertOk()
            ->assertJsonPath('status', 'processing');

        $pollToken = (string) $response->json('poll_token');
        $state = Cache::get(GenerateShopBriefOrderJob::cacheKey($pollToken));
        $this->assertSame('ready', $state['status'] ?? null);

        $order = Order::withoutGlobalScopes()->find($state['order_id'] ?? 0);
        $this->assertNotNull($order);
        $this->assertSame((int) $team->id, (int) $order->team_id);
        $this->assertStringStartsWith('PED-', (string) $order->order_number);
        $this->assertSame(816.0, (float) $order->total_amount);
        $items = $order->metadata['items'] ?? [];
        $this->assertSame('ASPARAGUS GREEN FRESH', $items[0]['name'] ?? null);
        $this->assertSame('PLUM FRESH', $items[1]['name'] ?? null);
        $this->assertSame(0.0, (float) ($items[1]['unit_price'] ?? -1));
        $this->assertSame($order->id, $state['order_id'] ?? null);
        $order->refresh();
        $this->assertSame($contact->id, $order->contact_id);
    }

    public function test_a_quote_failure_stays_on_the_same_team(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $this->partialMock(EstimatorProductQuoteService::class, function ($mock): void
        {
            $mock->shouldReceive('quote')->once()->andThrow(new \ErrorException('Array to string conversion'));
        });

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/from-brief', [
                'brief' => '3 ASPARAGUS GREEN FRESH',
            ]);

        $response->assertOk();
        $state = Cache::get(GenerateShopBriefOrderJob::cacheKey((string) $response->json('poll_token')));
        $this->assertSame('failed', $state['status'] ?? null);
        $this->assertSame((int) $team->id, (int) ($state['team_id'] ?? 0));
    }

    public function test_whatsapp_creates_a_shop_order_from_the_written_names(): void
    {
        [, $team] = $this->adminWithShopModules();
        Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'ACEITE CAÑUELAS X 1,5 L - UNIDAD',
            'code' => '7792180001665',
            'price' => 5488,
            'cost' => null,
            'markup_percent' => null,
        ]);

        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext((int) $team->user_id, (int) $team->id, '5491112345678');

        $out = $tools->execute('create_shop_order', [
            'products' => [
                ['name' => 'ACEITE CAÑUELAS X 1,5 L - UNIDAD', 'quantity' => 2],
            ],
        ]);

        $this->assertStringContainsString('WA-', $out);
        $this->assertStringContainsString('5.488,00 ARS', $out);

        $order = Order::withoutGlobalScopes()->where('team_id', $team->id)->first();
        $this->assertNotNull($order);
        $this->assertSame('whatsapp', $order->metadata['source'] ?? null);
        $this->assertSame('5491112345678', $order->metadata['phone'] ?? null);
        $this->assertSame(10976.0, (float) $order->total_amount);
    }

    public function test_assistant_opens_a_client_order_with_a_variant(): void
    {
        [$user, $team] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $team);
        $product = Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'Remera',
            'price' => 1000,
        ]);
        ProductVariant::factory()->create([
            'team_id' => $team->id,
            'product_id' => $product->id,
            'sku' => 'ROJO-M',
            'price' => 1500,
            'is_default' => false,
        ]);
        ProductVariant::factory()->create([
            'team_id' => $team->id,
            'product_id' => $product->id,
            'sku' => 'AZUL-L',
            'price' => 1800,
            'is_default' => false,
        ]);

        $tools = app(AssistantToolsService::class);
        $tools->setRequestContext($user->id, (int) $team->id, null);

        $pending = $tools->execute('create_shop_order', [
            'client' => 'Ana García',
            'products' => [
                ['name' => 'Remera', 'quantity' => 2],
            ],
        ]);
        $this->assertStringContainsString('tiene variantes', $pending);
        $this->assertStringContainsString('ROJO-M', $pending);
        $this->assertNull(Order::withoutGlobalScopes()->where('team_id', $team->id)->first());

        $out = $tools->execute('create_shop_order', [
            'client' => 'Ana García',
            'quote' => true,
            'products' => [
                ['name' => 'Remera', 'quantity' => 2, 'variant' => 'ROJO-M'],
            ],
        ]);

        $this->assertStringContainsString('Presupuesto armado para Ana García', $out);
        $this->assertStringContainsString('PED-', $out);
        $this->assertStringContainsString('Remera · ROJO-M', $out);
        $this->assertStringContainsString('2 x 1500', $out);

        $order = Order::withoutGlobalScopes()->where('team_id', $team->id)->first();
        $this->assertNotNull($order);
        $this->assertSame($contact->id, $order->contact_id);
        $this->assertSame(3000.0, (float) $order->total_amount);
        $this->assertSame('ROJO-M', $order->metadata['items'][0]['variant_label'] ?? null);
        $this->assertSame('Presupuesto armado desde el asistente.', $order->notes);
    }

    public function test_a_blank_order_opens_so_products_can_be_added(): void
    {
        [, $team, $token] = $this->adminWithShopModules();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders')
            ->assertCreated()
            ->assertJsonPath('data.items', []);

        $order = Order::withoutGlobalScopes()->find($response->json('data.id'));
        $this->assertNotNull($order);
        $this->assertSame($team->id, $order->team_id);
        $this->assertSame('shop_manual', $order->metadata['source'] ?? null);
        $this->assertSame(0.0, (float) $order->total_amount);
        $this->assertStringStartsWith('PED-', (string) $order->order_number);
    }

    public function test_a_blank_order_keeps_the_selected_contact(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $team);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders', [
                'contact_id' => $contact->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.contact.name', 'Ana García');

        $order = Order::withoutGlobalScopes()->find($response->json('data.id'));
        $this->assertSame($contact->id, $order->contact_id);
    }

    public function test_an_open_order_can_be_assigned_to_a_contact(): void
    {
        [$user, $team, $token] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $team);
        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-CONTACT01',
            'total_amount' => 0,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => ['source' => 'shop_manual', 'items' => []],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/shop/orders/'.$order->id, [
                'contact_id' => $contact->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.contact.name', 'Ana García');

        $this->assertSame($contact->id, $order->fresh()->contact_id);
    }

    public function test_an_order_line_can_have_more_than_500_units(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-QTY1440',
            'total_amount' => 0,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => ['source' => 'shop_manual', 'items' => []],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/shop/orders/'.$order->id, [
                'items' => [
                    ['name' => 'EGG FRESH (GRADE A)', 'quantity' => 1440, 'unit_price' => 10],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', 1440);

        $order->refresh();
        $this->assertSame(1440, (int) ($order->metadata['items'][0]['quantity'] ?? 0));
        $this->assertSame(14400.0, (float) $order->total_amount);
    }

    public function test_refresh_prices_rematches_catalog_products(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $product = Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'PLUM FRESH',
            'code' => 'PLUM-01',
            'price' => 420,
            'cost' => null,
            'markup_percent' => null,
        ]);
        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-REFRESH01',
            'total_amount' => 0,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => [
                'source' => 'shop_brief',
                'items' => [
                    [
                        'product_id' => null,
                        'name' => 'PLUM FRESH',
                        'quantity' => 2,
                        'unit_price' => 0,
                        'line_total' => 0,
                    ],
                ],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/refresh-prices')
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->assertJsonPath('data.items.0.unit_price', 420)
            ->assertJsonPath('data.total_amount', 840);

        $order->refresh();
        $this->assertSame($product->id, $order->metadata['items'][0]['product_id'] ?? null);
        $this->assertSame(840.0, (float) $order->total_amount);
    }

    public function test_refresh_prices_matches_an_english_name_through_its_spanish_translation(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $product = Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'Paleta de cerdo',
            'code' => 'CERDO-PALETA',
            'price' => 1500,
            'cost' => null,
            'markup_percent' => null,
        ]);
        Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'PAN RALLADO MAROLIO x500g',
            'code' => 'PAN-1',
            'price' => 800,
            'cost' => null,
            'markup_percent' => null,
        ]);
        Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'PAN RALLADO RIERA x500g',
            'code' => 'PAN-2',
            'price' => 900,
            'cost' => null,
            'markup_percent' => null,
        ]);
        $this->app->instance(ProductNameTranslator::class, new class extends ProductNameTranslator
        {
            public function spanishNames(array $names): array
            {
                $spanish = [
                    'PORK SHOULDER' => 'paleta de cerdo',
                    'BREAD CRUMBS' => 'pan rallado',
                ];
                $translated = [];
                foreach ($names as $name)
                {
                    $translated[$name] = $spanish[$name] ?? $name;
                }

                return $translated;
            }
        });
        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-TRANSLATE1',
            'total_amount' => 0,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => [
                'source' => 'shop_brief',
                'items' => [
                    ['product_id' => null, 'name' => 'PORK SHOULDER', 'quantity' => 1, 'unit_price' => 0, 'line_total' => 0],
                    ['product_id' => null, 'name' => 'BREAD CRUMBS', 'quantity' => 1, 'unit_price' => 0, 'line_total' => 0],
                ],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/refresh-prices')
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->assertJsonPath('data.items.0.name', 'Paleta de cerdo')
            ->assertJsonPath('data.items.0.unit_price', 1500)
            ->assertJsonPath('data.items.1.product_id', null)
            ->assertJsonPath('data.total_amount', 1500);
    }

    public function test_a_chosen_name_is_reused_before_asking_the_translator(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $first = Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'PAN RALLADO MAROLIO x500g',
            'code' => 'PAN-1',
            'price' => 800,
            'cost' => null,
            'markup_percent' => null,
        ]);
        $chosen = Product::factory()->create([
            'team_id' => $team->id,
            'name' => 'PAN RALLADO RIERA x500g',
            'code' => 'PAN-2',
            'price' => 900,
            'cost' => null,
            'markup_percent' => null,
        ]);
        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-ALIAS001',
            'total_amount' => 0,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => [
                'source' => 'shop_brief',
                'items' => [
                    ['product_id' => null, 'name' => 'BREAD CRUMBS', 'quantity' => 2, 'unit_price' => 0, 'line_total' => 0],
                    ['product_id' => null, 'name' => 'LUMPIA WRAPPER', 'quantity' => 1, 'unit_price' => 0, 'line_total' => 0],
                ],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/product-name-aliases', [
                'source' => 'BREAD CRUMBS',
                'product_id' => $chosen->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $chosen->id)
            ->assertJsonPath('data.name', 'PAN RALLADO RIERA x500g');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders/'.$order->id.'/refresh-prices')
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $chosen->id)
            ->assertJsonPath('data.items.0.name', 'PAN RALLADO RIERA x500g')
            ->assertJsonPath('data.items.0.unit_price', 900)
            ->assertJsonPath('data.items.1.product_id', null)
            ->assertJsonPath('data.total_amount', 1800);

        $this->assertSame(1, ProductNameAlias::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertNull(ProductNameAlias::withoutGlobalScope('team')->where('product_id', $first->id)->first());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/shop/product-name-aliases', [
                'source' => 'BREAD CRUMBS',
            ])
            ->assertOk();

        $this->assertSame(0, ProductNameAlias::withoutGlobalScope('team')->where('team_id', $team->id)->count());
    }

    public function test_a_contact_from_another_team_is_rejected(): void
    {
        [$user, , $token] = $this->adminWithShopModules();
        $contact = $this->contactFor($user, $user->ownedTeams()->first());
        $contact->forceFill(['team_id' => null])->save();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/shop/orders', [
                'contact_id' => $contact->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_id']);
    }

    /**
     * @return array{0: User, 1: \App\Models\Team, 2: string}
     */
    private function adminWithShopModules(): array
    {
        if (! Features::hasTeamFeatures())
        {
            $this->markTestSkipped('Jetstream team features disabled.');
        }

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        foreach (['products', 'orders'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'shopping-cart',
                    'description' => $key,
                    'is_core' => false,
                    'status' => 1,
                ],
            );
        }

        $this->enableTeamModules($team, ['products', 'orders']);
        $token = $user->createToken('idoneo-shop-test')->plainTextToken;

        return [$user->fresh(), $team->fresh(), $token];
    }

    private function contactFor(User $user, ?\App\Models\Team $team): Contact
    {
        return Contact::withoutGlobalScopes()->create([
            'team_id' => $team?->id,
            'name' => 'Ana',
            'surname' => 'García',
            'email' => 'ana-'.$user->id.'@norte.test',
            'language' => 'es',
            'status_id' => ContactStatus::query()->where('name', 'Lead')->value('id'),
            'creator_id' => $user->id,
            'responsible_id' => $user->id,
        ]);
    }
}
