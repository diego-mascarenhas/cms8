<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Services\GameExperienceService;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ChatSendWhatsAppConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);
    }

    private function userWithTeam(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }

    public function test_chat_send_returns_not_connected_when_local_whatsapp_is_disconnected(): void
    {
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        config(['whatsapp.customer_service_window.enabled' => false]);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'disconnected', 'number' => null], 200),
        ]);

        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $this->assertInstanceOf(Team::class, $team);
        $team->setSetting('whatsapp_from', '5491111223344');

        $response = $this->actingAs($user)->postJson(route('chat.send'), [
            'to' => '5491199988877',
            'message' => 'Hola desde Humano',
            'use_ai' => false,
        ]);

        $response->assertStatus(503);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('error', __('whatsapp.send.error.not_connected'));
    }

    public function test_chat_send_proceeds_when_local_whatsapp_is_connected(): void
    {
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        config(['whatsapp.customer_service_window.enabled' => false]);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '5491111223344'], 200),
            'http://127.0.0.1:3000/send-message' => Http::response(['id' => 'wa-test-1', 'success' => true], 200),
        ]);

        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $this->assertInstanceOf(Team::class, $team);
        $team->setSetting('whatsapp_from', '5491111223344');

        $response = $this->actingAs($user)->postJson(route('chat.send'), [
            'to' => '5491199988877',
            'message' => 'Hola desde Humano',
            'use_ai' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
    }

    public function test_only_successful_human_replies_credit_the_latest_inbound_for_this_team(): void
    {
        config([
            'whatsapp.driver' => 'local',
            'whatsapp.local.base_url' => 'http://127.0.0.1:3000',
            'whatsapp.customer_service_window.enabled' => false,
        ]);
        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response(['status' => 'connected', 'number' => '5491111223344']),
            'http://127.0.0.1:3000/send-message' => Http::sequence()
                ->push(['id' => 'outbound-only'])
                ->push(['skipped' => true])
                ->push(['error' => 'offline'], 503)
                ->push(['id' => 'reply']),
        ]);
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $team->setSetting('whatsapp_from', '5491111223344');
        $fields = [
            'channel' => 'whatsapp', 'from' => '5491199988877', 'to' => '5491111223344',
            'body' => 'Hello', 'direction' => 'inbound', 'status' => 'read',
        ];
        Conversation::create(['message_sid' => 'old'] + $fields);
        $inbound = Conversation::create(['message_sid' => 'latest'] + $fields)->refresh();
        Conversation::create(['message_sid' => 'another-team', 'to' => '34999999999'] + $fields);
        $this->mock(GameExperienceService::class)->shouldReceive('award')->once()
            ->with(
                $team->id,
                $user->id,
                'whatsapp_reply',
                'whatsapp:'.$inbound->id,
                \Mockery::on(fn ($date): bool => $inbound->created_at->equalTo($date)),
            );

        $payload = ['to' => $fields['from'], 'message' => 'Thanks'];
        $this->actingAs($user)->postJson(route('chat.send'), ['to' => '5491100000000'] + $payload)->assertOk();
        $this->postJson(route('chat.send'), $payload)->assertOk();
        $this->postJson(route('chat.send'), $payload)->assertStatus(500);
        $this->postJson(route('chat.send'), $payload)->assertOk();
    }

    public function test_chat_send_proceeds_when_the_status_probe_is_unreachable_but_the_number_is_linked(): void
    {
        config(['whatsapp.driver' => 'local']);
        config(['whatsapp.local.base_url' => 'http://127.0.0.1:3000']);
        config(['whatsapp.customer_service_window.enabled' => false]);

        Http::fake([
            'http://127.0.0.1:3000/status*' => Http::response('down', 503),
            'http://127.0.0.1:3000/send-message' => Http::response(['id' => 'wa-test-unreachable', 'success' => true], 200),
        ]);

        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $this->assertInstanceOf(Team::class, $team);
        $team->setSetting('whatsapp_from', '34613194131');

        $response = $this->actingAs($user)->postJson(route('chat.send'), [
            'to' => '5491199988877',
            'message' => 'Hola desde Humano',
            'use_ai' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
    }
}
