<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Support\DemoTeam;
use Database\Seeders\DemoApiTokenSeeder;
use Database\Seeders\DemoMcpTokenSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoMcpTokenSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_a_stable_demo_api_token(): void
    {
        $team = $this->createDemoTeam();

        $this->seed(DemoApiTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('Demo API', $tokens[0]['name']);
        $this->assertSame('test-demo-api-token', $tokens[0]['plain']);
        $this->assertSame(hash('sha256', 'test-demo-api-token'), $tokens[0]['hash']);
        $this->assertSame('*', $tokens[0]['abilities']);
        $this->assertNotNull(Team::findByPlainApiToken('test-demo-api-token'));
    }

    public function test_legacy_seeder_name_still_creates_the_demo_api_token(): void
    {
        $team = $this->createDemoTeam();

        $this->seed(DemoMcpTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('Demo API', $tokens[0]['name']);
        $this->assertSame('test-demo-api-token', $tokens[0]['plain']);
    }

    public function test_reseeding_restores_the_same_demo_api_token(): void
    {
        $team = $this->createDemoTeam();
        $this->seed(DemoApiTokenSeeder::class);

        $team->ensureApiToken('Demo API', 'rotated-token', '*');
        $this->assertCount(1, $team->fresh()->getApiTokens());

        $this->seed(DemoApiTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('test-demo-api-token', $tokens[0]['plain']);
        $this->assertNotNull(Team::findByPlainApiToken('test-demo-api-token'));
        $this->assertNull(Team::findByPlainApiToken('rotated-token'));
    }

    public function test_seeder_skips_when_demo_api_token_is_empty(): void
    {
        config(['humano_demo.api_token' => '']);
        $team = $this->createDemoTeam();

        $this->seed(DemoApiTokenSeeder::class);

        $this->assertSame([], $team->fresh()->getApiTokens());
    }

    public function test_seeder_renames_the_legacy_cursor_mcp_token(): void
    {
        $team = $this->createDemoTeam();
        $team->ensureApiToken('Cursor MCP', 'old-cursor-token', '*');

        $this->seed(DemoApiTokenSeeder::class);

        $tokens = $team->fresh()->getApiTokens();
        $this->assertCount(1, $tokens);
        $this->assertSame('Demo API', $tokens[0]['name']);
        $this->assertSame('test-demo-api-token', $tokens[0]['plain']);
        $this->assertNull(Team::findByPlainApiToken('old-cursor-token'));
    }

    public function test_seeded_demo_token_authenticates_mcp_and_team_apis(): void
    {
        config(['knowledge.mcp_enabled' => true]);
        $this->createDemoTeam();
        $this->seed(DemoApiTokenSeeder::class);

        $this->withToken('test-demo-api-token')->postJson('/mcp/cms8', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'ping',
        ])->assertSuccessful();

        $this->withToken('test-demo-api-token')
            ->getJson('/api/team/posts')
            ->assertSuccessful();

        $this->withToken('test-demo-api-token')
            ->getJson('/api/team/communications')
            ->assertSuccessful();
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
