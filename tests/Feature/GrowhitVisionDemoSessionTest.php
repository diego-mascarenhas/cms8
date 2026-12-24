<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionSessionService;
use App\Support\DemoTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrowhitVisionDemoSessionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/growhit-game/agents/vision-demo-session';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.growhit_credits.monthly_free' => 0]);
    }

    private function demoTeam(int $balance = 500): Team
    {
        $team = Team::factory()->create(['name' => 'Demo']);
        config(['registration.demo_team_ids' => [$team->id]]);
        app(AiWallet::class)->configure($team->id, 'prepaid', $balance, $team->user_id, $balance > 0 ? 'grant' : 'empty');

        return $team;
    }

    public function test_demo_sessions_require_a_configured_demo_team_and_wallet(): void
    {
        $this->postJson(self::URL)->assertStatus(503);
        $this->demoTeam(0);
        $this->postJson(self::URL)->assertStatus(402);
    }

    public function test_a_guest_can_open_a_demo_vision_session(): void
    {
        $team = $this->demoTeam();
        $this->assertTrue(DemoTeam::current()?->is($team));

        $response = $this->postJson(self::URL)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $sessionId = $response->json('sessionId');
        $this->assertIsString($sessionId);
        $this->assertSame([
            'team_id' => $team->id,
            'user_id' => null,
            'demo' => true,
        ], app(GrowhitVisionSessionService::class)->find($sessionId));
    }
}
