<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForgeInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://forge.laravel.com/api/orgs/demo/servers';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.forge.token' => 'fake', 'services.forge.organization' => 'demo']);
    }

    private function loginAs(string $role): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));
        $this->actingAs($user->refresh());
    }

    public function test_sync_is_global_paginated_and_repeatable(): void
    {
        $first = ['id' => '42', 'attributes' => ['name' => 'alpha', 'ip_address' => '192.0.2.1']];
        Http::fake([self::URL.'*' => Http::sequence()
            ->push(['data' => [$first], 'meta' => ['next_cursor' => 'next']])
            ->push(['data' => [['id' => '43', 'attributes' => ['name' => 'beta']]]])
            ->push(['data' => [['id' => '42', 'attributes' => ['name' => 'gamma', 'ip_address' => '192.0.2.2']]]])
            ->push([], 202)]);
        $this->artisan('servers:sync-forge')->assertSuccessful();
        $this->assertDatabaseHas('servers', [
            'provider' => 'forge', 'external_id' => '43', 'team_id' => null,
            'server_url' => null, 'username' => null,
        ]);
        $this->loginAs('root');
        $this->get(route('server.index'))->assertSee('Sincronizar Forge');
        $this->post(route('server.sync-forge'))->assertSessionHas('success');
        $this->assertDatabaseCount('servers', 2);
        $server = Server::withoutGlobalScopes()->where('provider', 'forge')->where('external_id', '42')->firstOrFail();
        $this->assertSame('192.0.2.2', $server->ip);
        $this->getJson(route('server.index', ['draw' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('recordsTotal', 2)->assertSee('gamma')->assertSee('Reiniciar');
        $this->post(route('server.reboot', $server))->assertSessionHas('success');
        Http::assertSent(fn ($request): bool => $request->url() === self::URL.'/42/actions'
            && $request->hasHeader('Authorization', 'Bearer fake') && $request['action'] === 'reboot');
        Http::assertSentCount(4);
    }

    public function test_matching_external_ids_do_not_mix_providers(): void
    {
        $other = Server::factory()->create(['team_id' => null, 'provider' => 'ovh', 'external_id' => '42']);
        Http::fake([self::URL => Http::response(['data' => [['id' => '42', 'attributes' => ['name' => 'alpha']]]])]);
        $this->loginAs('root');
        $this->post(route('server.sync-forge'))->assertSessionHas('success');
        $this->assertDatabaseHas('servers', ['provider' => 'forge', 'external_id' => '42', 'name' => 'alpha']);
        $this->assertDatabaseHas('servers', ['id' => $other->id, 'provider' => 'ovh', 'name' => $other->name]);
        $this->post(route('server.reboot', $other))->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_admin_cannot_access_global_servers_or_invoke_forge(): void
    {
        $server = Server::factory()->create(['team_id' => null, 'provider' => 'forge', 'external_id' => '42']);
        $this->loginAs('admin');
        $this->get(route('server.index'))->assertDontSee('Sincronizar Forge');
        $this->getJson(route('server.index', ['draw' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJsonPath('recordsTotal', 0);
        $this->post(route('server.sync-forge'))->assertRedirect('/misc-not-authorized');
        $this->post(route('server.reboot', $server))->assertRedirect('/misc-not-authorized');
        Http::assertNothingSent();
    }

    public function test_failures_do_not_trigger_retries_or_import_partial_results(): void
    {
        $this->loginAs('root');
        $this->post(route('server.reboot', Server::factory()->create()))->assertNotFound();
        config(['services.forge.token' => null]);
        $this->artisan('servers:sync-forge')->assertFailed();
        Http::assertNothingSent();
        config(['services.forge.token' => 'fake']);
        Http::fake([self::URL.'*' => Http::sequence()
            ->push(['data' => [['id' => '99', 'attributes' => ['name' => 'alpha']]], 'meta' => ['next_cursor' => 'next']])
            ->push([], 503)->push([], 503)]);
        $this->post(route('server.sync-forge'))->assertSessionHas('error');
        $this->assertDatabaseMissing('servers', ['provider' => 'forge', 'external_id' => '99']);
        $server = Server::factory()->create(['team_id' => null, 'provider' => 'forge', 'external_id' => '42']);
        $this->post(route('server.reboot', $server))->assertSessionHas('error');
        Http::assertSentCount(3);
    }
}
