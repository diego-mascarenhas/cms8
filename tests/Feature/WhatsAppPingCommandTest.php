<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Services\ChatAssistantReplyService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppPingCommandTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatsapp.driver' => 'local',
            'whatsapp.local.base_url' => 'http://localhost:3000',
            'whatsapp.local.webhook_secret' => null,
        ]);
        $this->team = Team::factory()->create();
        $this->team->setSetting('whatsapp_from', '34600000001');
        $this->team->setSetting('assistant_auto_respond', '0');
        Http::preventStrayRequests();
        Bus::fake();
        $this->mock(ChatAssistantReplyService::class)->shouldNotReceive('getReply');
    }

    public function test_whatsapp_ping_acknowledges_node_even_when_the_assistant_is_off(): void
    {
        config(['whatsapp.customer_service_window.enabled' => true]);
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true, 'ping' => true])]);

        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertOk()->assertExactJson(['status' => 'success', 'ping' => true]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'to' => '34600000000',
            'ping_id' => 'msg_ping_1',
            'team_id' => $this->team->id,
        ]);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
        Bus::assertNothingDispatched();
    }

    public function test_whatsapp_ping_is_case_insensitive(): void
    {
        $this->team->setSetting('assistant_auto_respond', '1');
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true, 'ping' => true])]);

        $this->postJson(route('webhook.whatsapp-local'), ['body' => ' /PING '] + $this->payload())
            ->assertOk()->assertJsonPath('ping', true);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
        Http::assertSentCount(1);
    }

    public function test_plain_ping_without_slash_is_not_a_command(): void
    {
        $this->seed([CountrySeeder::class, LanguageSeeder::class, ContactStatusSeeder::class]);
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true, 'id' => 'regular_reply'])]);
        $this->postJson(route('webhook.whatsapp-local'), ['body' => 'ping'] + $this->payload())
            ->assertOk()->assertJsonMissingPath('ping');
        $this->assertDatabaseHas('conversations', ['body' => 'ping', 'direction' => 'inbound']);
        Http::assertNotSent(fn (Request $request): bool => isset($request['ping_id']) || $request['body'] === 'pong');
    }

    public function test_invalid_or_blacklisted_ping_never_triggers_a_callback_or_creates_a_conversation(): void
    {
        foreach ([['is_direct_chat' => false], ['from_me' => true], ['team_id' => 9999]] as $flags)
        {
            $this->postJson(route('webhook.whatsapp-local'), $flags + $this->payload())
                ->assertOk()->assertJsonPath('reason', 'invalid_ping');
        }

        $this->team->setSetting('assistant_whatsapp_blacklist_numbers', '34600000000');
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertOk()->assertJsonPath('reason', 'blacklisted_sender');
        Http::assertNothingSent();
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
    }

    public function test_failed_callback_does_not_fall_back_to_a_regular_reply(): void
    {
        Http::fake(['localhost:3000/send-message' => Http::response([], 409)]);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertStatus(500)->assertJsonMissingPath('ping');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
    }

    private function payload(): array
    {
        return [
            'team_id' => $this->team->id,
            'from' => '34600000000',
            'to' => '34600000001',
            'id' => 'msg_ping_1',
            'body' => '/ping',
            'is_direct_chat' => true,
        ];
    }
}
