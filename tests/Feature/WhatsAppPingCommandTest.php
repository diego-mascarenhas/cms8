<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Services\ChatAssistantReplyService;
use App\Services\TeamInboundAssistantPolicy;
use App\Services\TeamSiteAssistantPromptService;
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

    public function test_invalid_pings_report_the_rejection_reason_without_triggering_a_callback(): void
    {
        foreach ([
            'not_direct_chat' => ['is_direct_chat' => false],
            'outbound_ping' => ['from_me' => true],
            'team_mismatch' => ['team_id' => 9999],
            'missing_ping_id' => ['id' => null],
        ] as $reason => $flags)
        {
            $this->postJson(route('webhook.whatsapp-local'), $flags + $this->payload())
                ->assertOk()->assertJsonPath('reason', $reason);
        }

        config(['whatsapp.local.webhook_secret' => 'test-secret']);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())->assertUnauthorized();
        Http::assertNothingSent();
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
    }

    public function test_assistant_blacklist_applies_to_messages_but_not_to_diagnostics(): void
    {
        $this->team->setSetting('assistant_whatsapp_blacklist_numbers', '34600000000');
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true, 'ping' => true])]);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertOk()->assertJsonPath('ping', true);
        $this->assertDatabaseCount('prospects', 0);

        $this->postJson(route('webhook.whatsapp-local'), ['body' => 'Hola', 'id' => 'regular'] + $this->payload())
            ->assertOk()->assertJsonPath('reason', 'blacklisted_sender');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_linked_peer_with_an_active_bot_can_run_a_diagnostic(): void
    {
        config(['humano_pricing.plan_access_team_ids' => [], 'humano_pricing.require_paid_plan_for_ai' => false]);
        $peer = Team::factory()->create();
        $peer->setSetting('assistant_auto_respond', '1');
        $peer->setSetting(TeamSiteAssistantPromptService::SETTING_KEY, 'chat:citas_y_ventas');
        $this->assertTrue(app(TeamInboundAssistantPolicy::class)->shouldSkipLinkedPeerAutoReply($this->team, '34600000000', $peer->id));
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true, 'ping' => true])]);

        $this->postJson(route('webhook.whatsapp-local'), ['peer_linked_team_id' => $peer->id] + $this->payload())
            ->assertOk()->assertJsonPath('ping', true);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
    }

    public function test_failed_callback_does_not_fall_back_to_a_regular_reply(): void
    {
        Http::fake(['localhost:3000/send-message' => Http::response([], 409)]);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertStatus(502)->assertJsonPath('reason', 'callback_http_409')->assertJsonMissingPath('ping');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('prospects', 0);
    }

    public function test_callback_connection_failure_has_a_distinct_diagnostic_code(): void
    {
        Http::fake(['localhost:3000/send-message' => Http::failedConnection()]);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertStatus(502)->assertJsonPath('reason', 'callback_unreachable');
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_a_regular_success_response_is_not_a_ping_acknowledgement(): void
    {
        Http::fake(['localhost:3000/send-message' => Http::response(['success' => true])]);
        $this->postJson(route('webhook.whatsapp-local'), $this->payload())
            ->assertStatus(502)->assertJsonPath('reason', 'invalid_callback_response');
        $this->assertDatabaseCount('conversations', 0);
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
