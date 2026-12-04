<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Module;
use App\Models\Order;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopOrderCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed(CurrencySeeder::class);
    }

    public function test_supplier_prices_convert_into_the_order_currency(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $arsId = (int) Currency::query()->where('code', 'ARS')->value('id');
        $usdId = (int) Currency::query()->where('code', 'USD')->value('id');
        ExchangeRate::query()->create([
            'base_currency' => 'USD',
            'target_currency' => 'ARS',
            'rate' => 1000,
            'date' => now()->toDateString(),
            'fetched_at' => now(),
        ]);

        $product = $this->pricedProduct($team, $usdId, 10);

        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-FX-ARS',
            'total_amount' => 0,
            'currency_id' => $arsId,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => ['items' => []],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/shop/orders/'.$order->id, [
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 10,
                    'price_currency_id' => $usdId,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.currency.code', 'ARS')
            ->assertJsonPath('data.items.0.unit_price', 10000)
            ->assertJsonPath('data.items.0.line_total', 20000)
            ->assertJsonPath('data.total_amount', 20000);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/shop/orders/'.$order->id, [
                'currency_id' => $usdId,
            ])
            ->assertOk()
            ->assertJsonPath('data.currency.code', 'USD')
            ->assertJsonPath('data.items.0.unit_price', 10)
            ->assertJsonPath('data.total_amount', 20);
    }

    public function test_changing_currency_without_a_rate_is_rejected(): void
    {
        [, $team, $token] = $this->adminWithShopModules();
        $arsId = (int) Currency::query()->where('code', 'ARS')->value('id');
        $eurId = (int) Currency::query()->where('code', 'EUR')->value('id');

        $order = Order::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'order_number' => 'PED-FX-NORATE',
            'total_amount' => 10,
            'currency_id' => $arsId,
            'payment_status' => 'pending',
            'delivery_status' => 'processing',
            'metadata' => [
                'items' => [[
                    'name' => 'Nalga',
                    'quantity' => 1,
                    'unit_price' => 10,
                    'line_total' => 10,
                ]],
            ],
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/shop/orders/'.$order->id, [
                'currency_id' => $eurId,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency_id');
    }

    /**
     * @return array{0: User, 1: Team, 2: string}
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

        foreach (['products', 'stores', 'orders'] as $key)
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

        $this->enableTeamModules($team, ['products', 'stores', 'orders']);
        $token = $user->createToken('idoneo-shop-test')->plainTextToken;

        return [$user->fresh(), $team->fresh(), $token];
    }

    private function pricedProduct(Team $team, int $currencyId, float $price): Product
    {
        $category = Category::withoutGlobalScopes()->create([
            'name' => 'Shop FX',
            'module_id' => null,
            'team_id' => $team->id,
            'parent_id' => null,
            'status' => true,
            'order' => 0,
        ]);

        return Product::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'name' => 'Nalga',
            'code' => 'NALGA-'.$team->id,
            'description' => 'Test',
            'price' => $price,
            'currency_id' => $currencyId,
            'category_id' => $category->id,
            'status' => true,
            'whatsapp_enabled' => true,
        ]);
    }
}
