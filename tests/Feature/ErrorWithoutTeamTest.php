<?php

namespace Tests\Feature;

use App\Helpers\TokenHelper;
use App\Http\Middleware\ModifyMenuBasedOnRole;
use App\Models\Team;
use App\Models\User;
use App\Support\DemoTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ErrorWithoutTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_without_team_is_joined_to_demo_team(): void
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $demo = $this->createDemoTeam();
        $user = User::factory()->create(['current_team_id' => null]);

        $this->actingAs($user->fresh());

        $response = $this->get('/dashboard');

        $this->assertNotSame(500, $response->status());
        $this->assertNotSame(route('error-without-team'), $response->headers->get('Location'));
        $this->assertTrue($user->fresh()->belongsToTeam($demo));
        $this->assertSame($demo->id, $user->fresh()->current_team_id);
        $this->assertSame('user', $user->fresh()->teamRole($demo->fresh())?->key);
    }

    public function test_user_with_another_team_is_not_moved_to_demo(): void
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $demo = $this->createDemoTeam();
        $user = User::factory()->create(['current_team_id' => null]);
        $ownTeam = Team::factory()->create([
            'user_id' => $user->id,
            'personal_team' => true,
        ]);
        $user->teams()->attach($ownTeam->id, ['role' => 'admin']);

        $this->actingAs($user->fresh());

        $middleware = app(ModifyMenuBasedOnRole::class);
        $request = Request::create('/dashboard', 'GET');
        $request->setUserResolver(fn () => Auth::user());
        $request->setRouteResolver(function () use ($request)
        {
            $route = new \Illuminate\Routing\Route(['GET'], '/dashboard', []);
            $route->name('dashboard');
            $route->bind($request);

            return $route;
        });

        $response = $middleware->handle($request, fn () => response('ok'));

        $this->assertSame('ok', $response->getContent());
        $this->assertSame($ownTeam->id, $user->fresh()->current_team_id);
        $this->assertFalse($user->fresh()->belongsToTeam($demo));
    }

    public function test_autologin_joins_demo_team_when_user_has_no_team(): void
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $demo = $this->createDemoTeam();
        $user = User::factory()->create(['current_team_id' => null]);
        $token = TokenHelper::generateSignedToken($user->fresh(), 'account_owner_autologin', 1);

        $response = $this->get(route('login.token', ['token' => $token]));

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($demo->id, $user->fresh()->current_team_id);
        $this->assertTrue($user->fresh()->belongsToTeam($demo));
    }

    public function test_error_without_team_page_does_not_crash_when_demo_team_is_missing(): void
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $user = User::factory()->create(['current_team_id' => null]);
        $user->assignRole('user');

        $this->actingAs($user->fresh());

        $this->get(route('error-without-team'))
            ->assertOk()
            ->assertSee('You are not authorized!');
    }

    public function test_menu_middleware_still_redirects_when_demo_team_is_missing(): void
    {
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $user = User::factory()->create(['current_team_id' => null]);
        $user->assignRole('user');

        $this->actingAs($user->fresh());

        $middleware = app(ModifyMenuBasedOnRole::class);
        $request = Request::create('/dashboard', 'GET');
        $request->setUserResolver(fn () => Auth::user());
        $request->setRouteResolver(function () use ($request)
        {
            $route = new \Illuminate\Routing\Route(['GET'], '/dashboard', []);
            $route->name('dashboard');
            $route->bind($request);

            return $route;
        });

        $response = $middleware->handle($request, fn () => response('should-not-reach'));

        $this->assertTrue($response->isRedirect());
        $this->assertSame(route('error-without-team'), $response->headers->get('Location'));
        $this->assertNull($user->fresh()->current_team_id);
    }

    private function createDemoTeam(): Team
    {
        $owner = User::factory()->create();
        $team = Team::factory()->create([
            'user_id' => $owner->id,
            'name' => DemoTeam::TEAM_NAME,
            'personal_team' => false,
        ]);
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->teams()->attach($team->id, ['role' => 'admin']);

        return $team;
    }
}
