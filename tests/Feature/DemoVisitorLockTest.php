<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Support\DemoVisitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DemoVisitorLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_login_marks_the_session_as_a_public_visitor(): void
    {
        $owner = $this->demoOwner();

        $this->get('/demo')
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($owner);
        $this->assertTrue(session(DemoVisitor::SESSION_KEY));
    }

    public function test_demo_visitor_can_open_a_list_but_cannot_store_sensitive_changes(): void
    {
        $this->demoOwner();
        $this->get('/demo');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Casa Litoral', false)
            ->assertSee('modo demo', false);

        $this->post(route('ticket.store'), [
            'subject' => 'No debería crearse',
            'description' => 'Intento de alta desde la demo pública',
            'priority' => 'medium',
        ])->assertRedirect();

        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_demo_visitor_json_write_returns_the_lock_alert_payload(): void
    {
        $this->demoOwner();
        $this->get('/demo');

        $this->postJson(route('ticket.store'), [
            'subject' => 'No debería crearse',
            'description' => 'Intento JSON desde la demo pública',
            'priority' => 'medium',
        ])
            ->assertForbidden()
            ->assertJsonPath('demo_locked', true)
            ->assertJsonPath('message', DemoVisitor::LOCK_MESSAGE);
    }

    public function test_demo_visitor_can_open_organization_and_cannot_run_livewire_writes(): void
    {
        $this->demoOwner();
        $this->get('/demo');

        $this->get(route('organization.index'))
            ->assertOk()
            ->assertSee('modo demo', false);

        $this->postJson(route('default-livewire.update'), [
            'components' => [[
                'snapshot' => '{}',
                'updates' => [],
                'calls' => [[
                    'path' => '',
                    'method' => 'reorder',
                    'params' => [1, [1]],
                ]],
            ]],
        ])
            ->assertForbidden()
            ->assertJsonPath('demo_locked', true);
    }

    public function test_demo_visitor_livewire_navbar_poll_is_allowed_without_the_lock_flash(): void
    {
        $this->demoOwner();
        $this->get('/demo');

        $response = $this->postLivewireUpdate('refreshOpenCount');

        $this->assertFalse($response->isRedirect());
        $this->assertNotSame(403, $response->status());
        $this->assertNull(session('demo_locked'));
    }

    public function test_demo_visitor_livewire_write_with_livewire_header_returns_json_instead_of_redirect(): void
    {
        $this->demoOwner();
        $this->get('/demo');

        $this->postLivewireUpdate('reorder', [1, [1]])
            ->assertForbidden()
            ->assertJsonPath('demo_locked', true)
            ->assertJsonPath('message', DemoVisitor::LOCK_MESSAGE);
    }

    /**
     * @param  list<mixed>  $params
     */
    private function postLivewireUpdate(string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'POST',
            route('default-livewire.update'),
            [],
            [],
            [],
            [
                'HTTP_X_LIVEWIRE' => '1',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'text/html',
            ],
            json_encode([
                'components' => [[
                    'snapshot' => '{}',
                    'updates' => [],
                    'calls' => [[
                        'path' => '',
                        'method' => $method,
                        'params' => $params,
                    ]],
                ]],
            ], JSON_THROW_ON_ERROR),
        );
    }

    public function test_normal_login_clears_the_demo_visitor_flag(): void
    {
        $owner = $this->demoOwner();
        $this->get('/demo');
        $this->assertTrue(session(DemoVisitor::SESSION_KEY));

        $this->post('/logout');

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $this->assertFalse((bool) session(DemoVisitor::SESSION_KEY, false));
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
