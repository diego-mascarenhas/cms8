<?php

namespace Tests\Feature;

use App\Enums\ProductCatalogStatus;
use App\Enums\ShoppingCartChannel;
use App\Models\Automation;
use App\Models\Category;
use App\Models\Module;
use App\Models\Order;
use App\Models\Product;
use App\Models\Team;
use App\Services\AssistantChatService;
use App\Services\AssistantToolsService;
use App\Services\ChatAssistantReplyService;
use App\Services\ShoppingCartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteAssistantShopReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_chat_uses_the_shared_customer_reply(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'products:assistant_catalogo',
            'channels' => Automation::normalizeChannels(['api' => true]),
            'is_active' => true,
        ]);

        $this->mock(AssistantChatService::class, function ($mock): void
        {
            $mock->shouldNotReceive('run');
        });
        $this->mock(ChatAssistantReplyService::class, function ($mock) use ($team): void
        {
            $mock->shouldReceive('getReply')
                ->once()
                ->withArgs(function (string $message, array $history, int $teamId, bool $withTools, $userId, $phone, ?string $promptKey, $contactId, $preview, $channel, $single, $guide, ?string $guestKey) use ($team): bool
                {
                    return $message === 'Quiero ver el catálogo'
                        && $teamId === $team->id
                        && $withTools === true
                        && $userId === null
                        && $promptKey === 'products:assistant_catalogo'
                        && $channel === 'web'
                        && $guestKey === 'visitor-gremond';
                })
                ->andReturn([
                    'success' => true,
                    'text' => 'Te muestro el catálogo.',
                    'routed_to' => 'Catálogo',
                ]);
        });

        $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Quiero ver el catálogo',
            'session_key' => 'visitor-gremond',
        ])
            ->assertOk()
            ->assertJsonPath('reply', 'Te muestro el catálogo.')
            ->assertJsonPath('routed_to', 'Catálogo');
    }

    public function test_guest_cart_add_and_confirm_then_absorb_into_the_contact_phone_cart(): void
    {
        $team = Team::factory()->create();
        $this->enableProducts($team);
        $category = Category::factory()->create([
            'team_id' => $team->id,
            'name' => 'Bolsos',
        ]);
        $product = Product::factory()->create([
            'team_id' => $team->id,
            'category_id' => $category->id,
            'name' => 'Mochila urbana',
            'code' => 'BOL-1',
            'price' => 15000,
            'catalog_status' => ProductCatalogStatus::Publish,
            'status' => true,
        ]);

        $tools = app(AssistantToolsService::class);
        $tools->clearRequestContext();
        $tools->setRequestContext(null, (int) $team->id, null, null, 'visitor-gremond');

        $added = $tools->execute('add_to_whatsapp_cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);
        $this->assertStringContainsString('Mochila urbana', $added);

        $carts = app(ShoppingCartService::class);
        $guest = $carts->findGuest((int) $team->id, 'visitor-gremond');
        $this->assertNotNull($guest);
        $this->assertSame(ShoppingCartChannel::PublicShop, $guest->channel);
        $this->assertSame(1, $carts->lines($guest)->count());

        $confirmed = $tools->execute('confirm_whatsapp_order', []);
        $this->assertStringContainsString('WEB-', $confirmed);
        $this->assertSame(0, $carts->lines($guest->fresh() ?? $guest)->count());
        $this->assertNotNull(Order::withoutGlobalScopes()->where('team_id', $team->id)->where('order_number', 'like', 'WEB-%')->first());

        $tools->setRequestContext(null, (int) $team->id, null, null, 'visitor-gremond');
        $tools->execute('add_to_whatsapp_cart', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $tools->setRequestContext(null, (int) $team->id, '5491112345678', null, 'visitor-gremond');
        $phoneCart = $carts->findWhatsApp((int) $team->id, '5491112345678');
        $this->assertNotNull($phoneCart);
        $this->assertSame(1, (int) $carts->lines($phoneCart)->first()->quantity);
        $this->assertSame(0, $carts->lines($carts->findGuest((int) $team->id, 'visitor-gremond'))->count());
    }

    private function enableProducts(Team $team): void
    {
        Module::query()->create([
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
        $team->enableModule('products');
    }
}
