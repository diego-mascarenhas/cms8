<?php

namespace Tests\Feature;

use App\Enums\ProductCatalogStatus;
use App\Models\Automation;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Team;
use App\Services\AssistantChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteAssistantShopReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_chat_lists_the_real_catalog_and_confirms_an_order(): void
    {
        $team = Team::factory()->create();
        $category = Category::factory()->create([
            'team_id' => $team->id,
            'name' => 'Bolsos',
        ]);
        Product::factory()->create([
            'team_id' => $team->id,
            'category_id' => $category->id,
            'name' => 'Mochila urbana',
            'code' => 'BOL-1',
            'price' => 15000,
            'catalog_status' => ProductCatalogStatus::Publish,
            'status' => true,
        ]);
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'channels' => Automation::normalizeChannels(['api' => true]),
            'is_active' => true,
        ]);
        $session = 'visitor-gremond';

        $this->mock(AssistantChatService::class, function ($mock): void
        {
            $mock->shouldNotReceive('run');
        });

        $catalog = $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Quiero ver el catálogo',
            'session_key' => $session,
        ])->assertOk();
        $this->assertSame('Catálogo', $catalog->json('routed_to'));
        $this->assertStringContainsString('Mochila urbana', (string) $catalog->json('reply'));

        $added = $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'quiero pedir Mochila urbana',
            'session_key' => $session,
        ])->assertOk();
        $this->assertStringContainsString('Mochila urbana', (string) $added->json('reply'));
        $this->assertStringContainsString('carrito', (string) $added->json('reply'));

        $cart = $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'ver el carrito',
            'session_key' => $session,
        ])->assertOk();
        $this->assertStringContainsString('Mochila urbana', (string) $cart->json('reply'));
        $this->assertStringContainsString('Total:', (string) $cart->json('reply'));

        $confirmed = $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'confirmá el pedido',
            'session_key' => $session,
        ])->assertOk();

        $reply = (string) $confirmed->json('reply');
        $this->assertStringContainsString('Pedido confirmado', $reply);
        $this->assertMatchesRegularExpression('/WEB-[A-Z0-9]+/', $reply);

        $this->assertNotNull(Order::withoutGlobalScopes()->where('team_id', $team->id)->first());
    }

    public function test_public_chat_lists_a_category_by_name(): void
    {
        $team = Team::factory()->create();
        $bolsos = Category::factory()->create([
            'team_id' => $team->id,
            'name' => 'Bolsos',
        ]);
        $billeteras = Category::factory()->create([
            'team_id' => $team->id,
            'name' => 'Billeteras',
        ]);
        Product::factory()->create([
            'team_id' => $team->id,
            'category_id' => $bolsos->id,
            'name' => 'Mochila urbana',
            'catalog_status' => ProductCatalogStatus::Publish,
        ]);
        Product::factory()->create([
            'team_id' => $team->id,
            'category_id' => $billeteras->id,
            'name' => 'Billetera chica',
            'catalog_status' => ProductCatalogStatus::Publish,
        ]);
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'channels' => Automation::normalizeChannels(['api' => true]),
            'is_active' => true,
        ]);

        $this->mock(AssistantChatService::class, function ($mock): void
        {
            $mock->shouldNotReceive('run');
        });

        $shown = $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Mostrame Bolsos',
        ])->assertOk();
        $reply = (string) $shown->json('reply');
        $this->assertStringContainsString('Mochila urbana', $reply);
        $this->assertStringNotContainsString('Billetera chica', $reply);
    }

    public function test_an_appointment_request_still_uses_the_assistant(): void
    {
        $team = Team::factory()->create();
        $automation = Automation::factory()->create([
            'team_id' => $team->id,
            'entry_prompt_key' => 'contacts:landing',
            'channels' => Automation::normalizeChannels(['api' => true]),
            'is_active' => true,
        ]);

        $this->mock(AssistantChatService::class, function ($mock): void
        {
            $mock->shouldReceive('run')
                ->once()
                ->andReturn([
                    'response' => 'Te ofrezco un horario.',
                    'routed_to' => 'Citas',
                ]);
        });

        $this->postJson(route('api.embed.automation.assistant', $automation->public_token), [
            'message' => 'Quiero una cita',
        ])
            ->assertOk()
            ->assertJsonPath('reply', 'Te ofrezco un horario.');
    }
}
