<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Module;
use App\Models\Product;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductLocalCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_delete_local_product(): void
    {
        $this->seed(CurrencySeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->assignRole($role);

        $module = Module::query()->create([
            'name' => 'Products',
            'key' => 'products',
            'level' => 1,
            'icon' => null,
            'description' => null,
            'is_core' => false,
            'group' => null,
            'order' => 0,
            'status' => 1,
        ]);

        $category = Category::query()->create([
            'name' => 'Test category',
            'module_id' => $module->id,
            'team_id' => $team->id,
            'description' => null,
            'parent_id' => null,
            'status' => true,
            'order' => 0,
        ]);

        $currencyId = Currency::query()->where('code', 'ARS')->value('id');
        $this->assertNotNull($currencyId);

        $product = Product::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'name' => 'Product to delete',
            'code' => 'DEL-001',
            'description' => 'Description',
            'price' => 10.00,
            'currency_id' => $currencyId,
            'category_id' => $category->id,
            'status' => true,
            'whatsapp_enabled' => true,
        ]);

        $response = $this->actingAs($user)->from(route('product.index'))
            ->delete(route('product.destroy', $product->id));

        $response->assertRedirect(route('product.index'));
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_admin_can_open_local_create_store_and_update_product(): void
    {
        $this->seed(CurrencySeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->assignRole($role);

        $module = Module::query()->create([
            'name' => 'Products',
            'key' => 'products',
            'level' => 1,
            'icon' => null,
            'description' => null,
            'is_core' => false,
            'group' => null,
            'order' => 0,
            'status' => 1,
        ]);

        $category = Category::query()->create([
            'name' => 'Ropa',
            'module_id' => $module->id,
            'team_id' => $team->id,
            'description' => null,
            'parent_id' => null,
            'status' => true,
            'order' => 0,
        ]);

        $currencyId = Currency::query()->where('code', 'ARS')->value('id');
        $this->assertNotNull($currencyId);

        $brand = Brand::factory()->create([
            'team_id' => $team->id,
            'name' => 'Gremond Summit',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'current_team_id' => $team->id,
        ]);

        $this->actingAs($user->fresh())->get(route('product.create'))
            ->assertOk()
            ->assertSee('name="brand_id"', false)
            ->assertSee('Gremond Summit', false)
            ->assertSee('for="catalog_status" class="form-label mb-0"', false)
            ->assertSee('style="min-height: 38px;"', false)
            ->assertSee('id="available_in_all_stores"', false);

        $this->assertDatabaseHas('stores', [
            'team_id' => $team->id,
            'code' => 'MAIN',
            'name' => 'Principal',
            'is_main' => true,
        ]);
        $mainStoreId = Store::withoutGlobalScope('team')->where('team_id', $team->id)->where('code', 'MAIN')->value('id');
        $this->assertNotNull($mainStoreId);

        $this->actingAs(User::query()->findOrFail($user->id))->post(route('product.store'), [
            'name' => 'Camiseta test',
            'code' => 'CAM-TEST-001',
            'barcode' => '7791111222333',
            'oem' => 'CAM-OEM-01',
            'description' => '<p>Algodón</p>',
            'short_description' => '<p>Resumen</p>',
            'price' => '12.50',
            'sale_price' => '10.00',
            'currency_id' => $currencyId,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'catalog_status' => 'publish',
            'stock_status' => 'instock',
            'manage_stock' => '0',
            'whatsapp_enabled' => '1',
            'store_id' => (string) $mainStoreId,
        ])->assertRedirect(route('product.index'));

        $product = Product::withoutGlobalScope('team')->where('team_id', $team->id)->where('name', 'Camiseta test')->first();
        $this->assertNotNull($product);
        $this->assertSame((int) $mainStoreId, (int) $product->store_id);
        $this->assertSame('7791111222333', $product->barcode);
        $this->assertSame('CAM-OEM-01', $product->oem);
        $this->assertSame($brand->id, $product->brand_id);

        $this->actingAs(User::query()->findOrFail($user->id))
            ->get(route('product.edit', $product->id))
            ->assertOk()
            ->assertSee('name="brand_id"', false)
            ->assertSee('Gremond Summit', false);

        $this->actingAs(User::query()->findOrFail($user->id))->put(route('product.update', $product->id), [
            'name' => 'Camiseta test actualizada',
            'code' => 'CAM-TEST-001',
            'barcode' => '7791111222444',
            'oem' => 'CAM-OEM-02',
            'description' => '<p>Algodón orgánico</p>',
            'short_description' => '<p>Resumen nuevo</p>',
            'price' => '14.00',
            'sale_price' => '',
            'currency_id' => $currencyId,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'catalog_status' => 'draft',
            'stock_status' => 'outofstock',
            'manage_stock' => '1',
            'stock_quantity' => '5',
            'whatsapp_enabled' => '0',
        ])->assertRedirect(route('product.index'));

        $product->refresh();
        $this->assertSame('Camiseta test actualizada', $product->name);
        $this->assertSame('7791111222444', $product->barcode);
        $this->assertSame('CAM-OEM-02', $product->oem);
        $this->assertSame($brand->id, $product->brand_id);
        $this->assertFalse($product->whatsapp_enabled);
        $this->assertSame('draft', $product->catalog_status->value);
        $this->assertTrue($product->manage_stock);
        $this->assertSame(5, $product->stock_quantity);
        $this->assertNull($product->sale_price);
    }

    public function test_admin_can_upload_product_image_from_backend_form(): void
    {
        Storage::fake('public');

        $role = Role::firstOrCreate(['name' => 'admin']);
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->assignRole($role);

        $response = $this->actingAs($user->fresh())
            ->post(route('product.images.store'), [
                'name' => 'Camiseta básica',
                'file' => UploadedFile::fake()->image('foto.jpg', 800, 600),
            ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.original.filename', 'camiseta-basica.jpg')
            ->assertJsonPath('data.sizes.0.filename', 'camiseta-basica-thumb-300x300.jpg')
            ->assertJsonPath('data.sizes.1.filename', 'camiseta-basica-square-1080x1080.jpg');

        $this->assertStringContainsString('-square-1080x1080.', (string) $response->json('data.image'));
        Storage::disk('public')->assertExists((string) $response->json('data.original.path'));
    }
}
