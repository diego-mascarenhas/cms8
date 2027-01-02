<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Support\DemoTeam;
use Database\Seeders\DemoMcpTokenSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoMcpTokenSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_a_stable_demo_mcp_token(): void
    {
        $team = $this->createDemoTeam();

        $this->seed(DemoMcpTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('Cursor MCP', $tokens[0]['name']);
        $this->assertSame('test-demo-mcp-token', $tokens[0]['plain']);
        $this->assertSame(hash('sha256', 'test-demo-mcp-token'), $tokens[0]['hash']);
        $this->assertNotNull(Team::findByPlainApiToken('test-demo-mcp-token'));
    }

    public function test_reseeding_restores_the_same_demo_mcp_token(): void
    {
        $team = $this->createDemoTeam();
        $this->seed(DemoMcpTokenSeeder::class);

        $team->ensureApiToken('Cursor MCP', 'rotated-token', '*');
        $this->assertCount(1, $team->fresh()->getApiTokens());

        $this->seed(DemoMcpTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('test-demo-mcp-token', $tokens[0]['plain']);
        $this->assertNotNull(Team::findByPlainApiToken('test-demo-mcp-token'));
        $this->assertNull(Team::findByPlainApiToken('rotated-token'));
    }

    public function test_seeder_skips_when_demo_mcp_token_is_empty(): void
    {
        config(['knowledge.demo_mcp_token' => '']);
        $team = $this->createDemoTeam();

        $this->seed(DemoMcpTokenSeeder::class);

        $this->assertSame([], $team->fresh()->getApiTokens());
    }

    public function test_seeded_demo_token_authenticates_mcp(): void
    {
        config(['knowledge.mcp_enabled' => true]);
        $this->createDemoTeam();
        $this->seed(DemoMcpTokenSeeder::class);

        $this->withToken('test-demo-mcp-token')->postJson('/mcp/cms8', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'ping',
        ])->assertSuccessful();
    }

    private function createDemoTeam(): Team
    {
        $owner = User::factory()->withPersonalTeam()->create([
            'email' => DemoTeam::ADMIN_EMAILS[0],
        ]);

        $team = $owner->ownedTeams()->first();
        $team->forceFill(['name' => DemoTeam::TEAM_NAME])->save();

        return $team->fresh();
    }
}
