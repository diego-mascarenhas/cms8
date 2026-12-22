<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrowhitVisionUsageTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-usage';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.stripe.growhit_credits.monthly_free' => 0,
            'services.growhit_vision.agent_key' => 'vision-agent-test-key',
        ]);
    }

    private function manager(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        $user->assignRole('admin');

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(string $sessionId, string $turnId = 'turn-1'): array
    {
        return [
            'sessionId' => $sessionId,
            'turnId' => $turnId,
            'audioSeconds' => 2,
            'promptTokens' => 40,
            'completionTokens' => 12,
            'model' => 'gpt-4o-mini',
            'heard' => 'Hola',
            'text' => 'Sí, te veo.',
        ];
    }

    public function test_usage_requires_the_agent_key_and_a_live_session(): void
    {
        config(['services.growhit_vision.agent_key' => '']);
        $this->postJson(self::URL, $this->payload('11111111-1111-1111-1111-111111111111'))
            ->assertStatus(503);

        config(['services.growhit_vision.agent_key' => 'vision-agent-test-key']);
        $this->postJson(self::URL, $this->payload('11111111-1111-1111-1111-111111111111'))
            ->assertForbidden();
        $this->withHeader('X-Growhit-Vision-Agent', 'wrong-key')
            ->postJson(self::URL, $this->payload('11111111-1111-1111-1111-111111111111'))
            ->assertForbidden();
        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, $this->payload('11111111-1111-1111-1111-111111111111'))
            ->assertNotFound();
        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, ['sessionId' => 'bad'])
            ->assertUnprocessable();
    }

    public function test_the_worker_records_voice_and_token_usage_for_a_player_session(): void
    {
        $user = $this->manager();
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 500, $user->id, 'grant');
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->current_team_id, $user->id, false);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, $this->payload($sessionId))
            ->assertOk()
            ->assertJsonPath('recorded', true);

        $this->assertDatabaseHas('voice_recognition_usage_logs', [
            'team_id' => $user->current_team_id,
            'user_id' => $user->id,
            'seconds' => 2,
            'source' => 'growhit-vision',
            'external_ref' => $sessionId.':turn-1',
        ]);
        $this->assertDatabaseHas('token_usage_logs', [
            'team_id' => $user->current_team_id,
            'service' => 'GrowhitVisionAgent',
        ]);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, $this->payload($sessionId))
            ->assertOk();
        $this->assertSame(1, \App\Models\VoiceRecognitionUsageLog::query()->where('external_ref', $sessionId.':turn-1')->count());
    }

    public function test_demo_usage_is_billed_to_the_demo_session_team(): void
    {
        $user = $this->manager();
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 500, $user->id, 'grant');
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->current_team_id, null, true);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, $this->payload($sessionId, 'demo-1'))
            ->assertOk();

        $this->assertDatabaseHas('voice_recognition_usage_logs', [
            'team_id' => $user->current_team_id,
            'user_id' => null,
            'seconds' => 2,
            'source' => 'growhit-vision-demo',
        ]);
        $this->assertDatabaseHas('token_usage_logs', [
            'team_id' => $user->current_team_id,
            'service' => 'GrowhitVisionDemoAgent',
        ]);
    }

    public function test_usage_stops_when_the_wallet_cannot_spend(): void
    {
        $user = $this->manager();
        app(AiWallet::class)->configure($user->current_team_id, 'prepaid', 0, $user->id, 'empty');
        $sessionId = app(GrowhitVisionSessionService::class)->open($user->current_team_id, $user->id, false);

        $this->withHeader('X-Growhit-Vision-Agent', 'vision-agent-test-key')
            ->postJson(self::URL, $this->payload($sessionId))
            ->assertStatus(402);
        $this->assertDatabaseMissing('voice_recognition_usage_logs', [
            'team_id' => $user->current_team_id,
            'source' => 'growhit-vision',
        ]);
    }
}
