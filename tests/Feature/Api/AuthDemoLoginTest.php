<?php

namespace Tests\Feature\Api;

use App\Models\Team;
use App\Models\User;
use App\Support\DemoVisitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthDemoLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_api_login_returns_a_token_for_the_demo_team_owner(): void
    {
        $owner = $this->demoOwner();

        $response = $this->postJson('/api/auth/demo');

        $response->assertOk()
            ->assertJsonPath('email', $owner->email)
            ->assertJsonPath('user.id', $owner->id)
            ->assertJsonPath('current_team.id', $owner->current_team_id)
            ->assertJsonPath('current_team.name', 'Demo');

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($owner->id, $owner->fresh()->id);
        $this->assertSame(
            DemoVisitor::TOKEN_NAME,
            PersonalAccessToken::findToken((string) $response->json('token'))?->name,
        );
    }

    public function test_demo_api_login_returns_not_found_when_the_demo_team_is_missing(): void
    {
        $this->postJson('/api/auth/demo')
            ->assertNotFound()
            ->assertJsonPath('message', 'Demo team not found.');
    }

    public function test_demo_api_token_can_read_the_dashboard_but_cannot_write(): void
    {
        $this->demoOwner();

        $token = (string) $this->postJson('/api/auth/demo')->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/auth/profile', [
                'name' => 'No debería cambiar',
                'email' => 'admin@growhit.net',
            ])
            ->assertForbidden()
            ->assertJsonPath('demo_locked', true)
            ->assertJsonPath('message', DemoVisitor::LOCK_MESSAGE);
    }

    public function test_demo_api_token_can_log_out(): void
    {
        $this->demoOwner();

        $token = (string) $this->postJson('/api/auth/demo')->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_password_login_still_issues_a_writable_access_token(): void
    {
        $owner = $this->demoOwner();

        $token = (string) $this->postJson('/api/auth/login', [
            'email' => $owner->email,
            'password' => 'password',
        ])->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson('/api/auth/profile', [
                'name' => $owner->name,
                'email' => $owner->email,
            ])
            ->assertOk();
    }

    private function demoOwner(): User
    {
        Role::firstOrCreate(['name' => 'admin']);

        $owner = User::factory()->create([
            'email' => 'admin@growhit.net',
            'password' => bcrypt('password'),
        ]);
        $owner->assignRole('admin');

        $team = Team::factory()->create([
            'name' => 'Demo',
            'user_id' => $owner->id,
            'personal_team' => false,
        ]);

        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->teams()->attach($team->id, ['role' => 'admin']);

        $this->enableTeamModules($team, ['tickets', 'dashboard']);

        return $owner->fresh();
    }
}
