<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\ForgeRebootCheck;
use App\Services\ReverseDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
        Cache::flush();
        foreach (['8.2' => '8.2.37', '8.3' => '8.3.38', '8.4' => '8.4.29', '8.5' => '8.5.14', '8.6' => '8.6.1'] as $branch => $patch)
        {
            Cache::put('php.latest.'.$branch, $patch, now()->addHour());
        }
        $this->mock(ForgeRebootCheck::class, function ($mock): void
        {
            $mock->shouldReceive('inspect')->zeroOrMoreTimes()->andReturn([
                'reboot_required' => false,
                'php_packages' => [],
            ]);
        });
        $this->mock(ReverseDns::class, function ($mock): void
        {
            $mock->shouldReceive('lookup')->zeroOrMoreTimes()->andReturnUsing(function (?string $ip): ?string
            {
                return match ($ip)
                {
                    '192.0.2.1' => 'alpha.example.test',
                    '192.0.2.2' => 'gamma.example.test',
                    default => null,
                };
            });
        });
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
        $ready = ['is_ready' => true, 'connection_status' => 'successful', 'revoked' => false];
        $first = ['id' => '42', 'attributes' => ['name' => 'alpha', 'ip_address' => '192.0.2.1'] + $ready];
        $servers = Http::sequence()
            ->push(['data' => [$first], 'meta' => ['next_cursor' => 'next']])
            ->push(['data' => [['id' => '43', 'attributes' => ['name' => 'beta'] + $ready]]])
            ->push(['data' => [['id' => '42', 'attributes' => ['name' => 'gamma', 'type' => 'app', 'ip_address' => '192.0.2.2'] + $ready]]]);
        Http::fake(function ($request) use ($servers)
        {
            if (str_contains($request->url(), '/42/monitors'))
            {
                return Http::response(['data' => [['id' => '1', 'attributes' => [
                    'type' => 'disk', 'operator' => 'gte', 'threshold' => 90, 'minutes' => 5,
                    'status' => 'installed', 'state' => 'ALERT', 'state_changed_at' => '2026-12-26T10:00:00Z',
                ]]]]);
            }
            if (str_contains($request->url(), '/php/versions'))
            {
                return Http::response(['data' => []]);
            }
            if (str_contains($request->url(), '/monitors'))
            {
                return Http::response(['data' => []]);
            }
            if (str_ends_with($request->url(), '/actions'))
            {
                return Http::response([], 202);
            }

            return $servers($request, []);
        });
        $this->artisan('servers:sync-forge')->assertSuccessful();
        $this->assertDatabaseHas('servers', [
            'provider' => 'forge', 'external_id' => '43', 'team_id' => null,
            'server_url' => null, 'username' => null,
        ]);
        $this->loginAs('root');
        $this->get(route('server.index'))->assertSee('Sincronizar Forge')->assertSee('Alertas activas en alpha');
        $this->post(route('server.sync-forge'))->assertSessionHas('success');
        $this->assertDatabaseCount('servers', 2);
        $server = Server::withoutGlobalScopes()->where('provider', 'forge')->where('external_id', '42')->firstOrFail();
        $this->assertSame('192.0.2.2', $server->ip);
        $this->assertSame('gamma.example.test', $server->server_url);
        $this->assertSame(\App\Enums\ServerStatus::Active, $server->status_id);
        $this->assertSame('app', $server->data['type'] ?? null);
        $this->getJson(route('server.index', ['draw' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('recordsTotal', 2)->assertSee('gamma')->assertSee('Forge')
            ->assertSee('Aplicaci\u00f3n', false)
            ->assertSee('gamma.example.test')->assertSee('Reiniciar')->assertSee('Activo')->assertSee('Disco')
            ->assertSee('server\/'.$server->id, false)
            ->assertSee('ti-eye ti-sm me-2', false)->assertSee('ti-refresh ti-sm', false)
            ->assertDontSee('btn-icon', false);
        $this->post(route('server.reboot', $server))->assertSessionHas('success');
        Http::assertSent(fn ($request): bool => $request->url() === self::URL.'/42/actions'
            && $request->hasHeader('Authorization', 'Bearer fake') && $request['action'] === 'reboot');
        Http::assertSentCount(10);
    }

    public function test_sync_does_not_reuse_a_hostname_owned_by_another_server(): void
    {
        Server::factory()->create(['server_url' => 'alpha.example.test']);
        Http::fake([
            self::URL.'/42/php/versions*' => Http::response(['data' => []]),
            self::URL.'/42/monitors*' => Http::response(['data' => []]),
            self::URL => Http::response(['data' => [['id' => '42', 'attributes' => [
                'name' => 'alpha', 'ip_address' => '192.0.2.1',
            ]]]]),
        ]);
        $this->artisan('servers:sync-forge')->assertSuccessful();
        $this->assertDatabaseHas('servers', [
            'provider' => 'forge', 'external_id' => '42', 'server_url' => null,
        ]);
        $this->assertDatabaseHas('servers', ['server_url' => 'alpha.example.test', 'provider' => null]);
    }

    public function test_matching_external_ids_do_not_mix_providers(): void
    {
        $other = Server::factory()->create(['team_id' => null, 'provider' => 'ovh', 'external_id' => '42']);
        Http::fake([
            self::URL.'/42/php/versions*' => Http::response(['data' => []]),
            self::URL.'/42/monitors*' => Http::response(['data' => []]),
            self::URL => Http::response(['data' => [['id' => '42', 'attributes' => ['name' => 'alpha']]]]),
        ]);
        $this->loginAs('root');
        $this->post(route('server.sync-forge'))->assertSessionHas('success');
        $this->assertDatabaseHas('servers', ['provider' => 'forge', 'external_id' => '42', 'name' => 'alpha']);
        $this->assertDatabaseHas('servers', ['id' => $other->id, 'provider' => 'ovh', 'name' => $other->name]);
        $this->post(route('server.reboot', $other))->assertNotFound();
        Http::assertSentCount(3);
    }

    public function test_root_can_open_the_forge_server_detail(): void
    {
        $server = Server::factory()->create([
            'team_id' => null, 'provider' => 'forge', 'external_id' => '42',
            'name' => 'palacio', 'ip' => '192.0.2.8', 'server_url' => 'palacio.example.test',
        ]);
        Http::fake([
            self::URL.'/42' => Http::response(['data' => ['id' => '42', 'attributes' => [
                'name' => 'palacio', 'type' => 'app', 'provider' => 'hetzner', 'region' => 'fsn1',
                'size' => 'cx22', 'ubuntu_version' => '24.04', 'php_version' => 'php84',
                'ip_address' => '192.0.2.8', 'private_ip_address' => '10.0.0.8', 'is_ready' => true,
                'connection_status' => 'successful',
            ]]]),
            self::URL.'/42/sites*' => Http::response(['data' => [['id' => '7', 'attributes' => [
                'name' => 'cms8.test', 'status' => 'installed', 'url' => 'https://cms8.test',
                'php_version' => 'php84', 'https' => true,
                'repository' => ['url' => 'idoneo/cms8', 'branch' => 'main'],
            ]]]]),
            self::URL.'/42/monitors*' => Http::response(['data' => [['id' => '9', 'attributes' => [
                'type' => 'disk', 'operator' => 'gte', 'threshold' => 90, 'minutes' => 5,
                'status' => 'installed', 'state' => 'ALERT', 'state_changed_at' => '2026-12-26T10:00:00Z',
            ]]]]),
            self::URL.'/42/background-processes*' => Http::response(['data' => [['id' => '11', 'attributes' => [
                'command' => 'php artisan queue:work redis', 'user' => 'forge',
                'directory' => '/home/forge/cms8.test', 'processes' => 2, 'status' => 'running',
            ]]]]),
            self::URL.'/42/scheduled-jobs*' => Http::response(['data' => [['id' => '12', 'attributes' => [
                'name' => 'Schedule', 'command' => 'php artisan schedule:run', 'status' => 'installed',
                'user' => 'forge', 'frequency' => 'Minutely', 'cron' => '* * * * *',
                'next_run_time' => '2026-12-26T21:21:00+01:00',
            ]]]]),
            self::URL.'/42/database/backups*' => Http::response(['data' => [['id' => '13', 'attributes' => [
                'name' => 'Daily', 'provider' => 'custom', 'bucket' => 'palacio', 'directory' => 'db/',
                'schedule' => 'daily', 'displayable_schedule' => 'Daily at 00:30',
                'next_run_time' => '2026-12-27T00:30:00+01:00', 'status' => 'installed', 'retention' => 90,
            ]]]]),
            self::URL.'/42/php/versions*' => Http::response(['data' => [['id' => '21', 'attributes' => [
                'version' => '8.4', 'binary_name' => 'php8.4', 'patch_version' => '8.4.29',
                'package_version' => '8.4.29-1', 'status' => 'installed',
            ]]]]),
        ]);
        $this->loginAs('root');
        $this->get(route('server.show', $server))
            ->assertOk()
            ->assertSee('Detalle del servidor en Forge')
            ->assertSee('fsn1')
            ->assertSee('php84')
            ->assertSee('10.0.0.8')
            ->assertSee('palacio.example.test')
            ->assertSee('cms8.test')
            ->assertSee('idoneo/cms8')
            ->assertSee('Aplicación')
            ->assertSee('Este servidor tiene alertas activas.')
            ->assertSee('Disco')
            ->assertSee('Alerta')
            ->assertSee('Colas')
            ->assertSee('php artisan queue:work redis')
            ->assertSee('/home/forge/cms8.test')
            ->assertSee('En ejecución')
            ->assertSee('Schedulers')
            ->assertSee('php artisan schedule:run')
            ->assertSee('* * * * *')
            ->assertSee('Backups')
            ->assertSee('Daily at 00:30')
            ->assertSee('PHP')
            ->assertSee('8.4.29')
            ->assertDontSee('Hay actualizaciones de PHP disponibles.')
            ->assertDontSee('Este servidor necesita reiniciarse')
            ->assertSee('90 días')
            ->assertSee('palacio')
            ->assertSee('<th class="text-center">Estado</th>', false)
            ->assertSee('<th class="text-center">HTTPS</th>', false)
            ->assertSee('<td class="text-center">', false)
            ->assertDontSee('No hay colas en este servidor.')
            ->assertDontSee('No hay schedulers en este servidor.')
            ->assertDontSee('No hay backups en este servidor.')
            ->assertDontSee('>—</td>', false)
            ->assertDontSee('>—</', false);
        $this->assertSame('app', $server->fresh()->data['type'] ?? null);
        $this->loginAs('admin');
        $this->get(route('server.show', $server))->assertNotFound();
        Http::assertSentCount(7);
    }

    public function test_forge_detail_shows_empty_queues_schedulers_and_backups(): void
    {
        $server = Server::factory()->create([
            'team_id' => null, 'provider' => 'forge', 'external_id' => '42',
            'name' => 'palacio', 'ip' => '192.0.2.8',
        ]);
        Http::fake([
            self::URL.'/42' => Http::response(['data' => ['id' => '42', 'attributes' => [
                'name' => 'palacio', 'is_ready' => true, 'connection_status' => 'successful',
            ]]]),
            self::URL.'/42/sites*' => Http::response(['data' => []]),
            self::URL.'/42/monitors*' => Http::response(['data' => []]),
            self::URL.'/42/background-processes*' => Http::response(['data' => []]),
            self::URL.'/42/scheduled-jobs*' => Http::response(['data' => []]),
            self::URL.'/42/database/backups*' => Http::response(['data' => []]),
            self::URL.'/42/php/versions*' => Http::response(['data' => []]),
        ]);
        $this->loginAs('root');
        $this->get(route('server.show', $server))
            ->assertOk()
            ->assertSee('No hay colas en este servidor.')
            ->assertSee('No hay schedulers en este servidor.')
            ->assertSee('No hay backups en este servidor.')
            ->assertSee('No hay versiones de PHP en este servidor.')
            ->assertDontSee('>—</td>', false);
        Http::assertSentCount(7);
    }

    public function test_forge_detail_fails_when_queues_cannot_be_read(): void
    {
        $server = Server::factory()->create([
            'team_id' => null, 'provider' => 'forge', 'external_id' => '42', 'name' => 'palacio',
        ]);
        Http::fake([
            self::URL.'/42' => Http::response(['data' => ['id' => '42', 'attributes' => ['name' => 'palacio']]]),
            self::URL.'/42/sites*' => Http::response(['data' => []]),
            self::URL.'/42/monitors*' => Http::response(['data' => []]),
            self::URL.'/42/background-processes*' => Http::response([], 503),
            self::URL.'/42/scheduled-jobs*' => Http::response(['data' => []]),
            self::URL.'/42/database/backups*' => Http::response(['data' => []]),
            self::URL.'/42/php/versions*' => Http::response(['data' => []]),
        ]);
        $this->loginAs('root');
        $this->get(route('server.show', $server))
            ->assertOk()
            ->assertSee('No se pudieron leer las colas del servidor.')
            ->assertSee('No hay colas en este servidor.');
        Http::assertSentCount(5);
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
        $this->post(route('server.php-update', [$server, 21]))->assertRedirect('/misc-not-authorized');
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
        $servers = Http::sequence()
            ->push(['data' => [['id' => '99', 'attributes' => ['name' => 'alpha']]], 'meta' => ['next_cursor' => 'next']])
            ->push([], 503);
        Http::fake(function ($request) use ($servers)
        {
            if (str_contains($request->url(), '/php/versions'))
            {
                return Http::response(['data' => []]);
            }
            if (str_contains($request->url(), '/monitors'))
            {
                return Http::response(['data' => []]);
            }
            if (str_ends_with($request->url(), '/actions'))
            {
                return Http::response([], 503);
            }

            return $servers($request, []);
        });
        $this->post(route('server.sync-forge'))->assertSessionHas('error');
        $this->assertDatabaseMissing('servers', ['provider' => 'forge', 'external_id' => '99']);
        $server = Server::factory()->create(['team_id' => null, 'provider' => 'forge', 'external_id' => '42']);
        $this->post(route('server.reboot', $server))->assertSessionHas('error');
        Http::assertSentCount(3);
    }

    public function test_detail_and_list_show_reboot_and_php_update_alerts(): void
    {
        $this->mock(ForgeRebootCheck::class, function ($mock): void
        {
            $mock->shouldReceive('inspect')->zeroOrMoreTimes()->andReturn([
                'reboot_required' => true,
                'php_packages' => [
                    ['version' => '8.3', 'installed' => '8.3.37-1', 'candidate' => '8.3.38-1'],
                ],
            ]);
        });
        $server = Server::factory()->create([
            'team_id' => null, 'provider' => 'forge', 'external_id' => '42',
            'name' => 'palacio', 'ip' => '192.0.2.8',
        ]);
        Http::fake(function ($request)
        {
            if ($request->method() === 'PUT' && str_contains($request->url(), '/php/versions/21'))
            {
                return Http::response([], 202);
            }
            if (str_contains($request->url(), '/php/versions/21'))
            {
                return Http::response(['data' => ['id' => '21', 'attributes' => [
                    'version' => '8.3', 'patch_version' => '8.3.37', 'package_version' => '8.3.37-1', 'status' => 'installed',
                ]]]);
            }
            if (str_contains($request->url(), '/php/versions'))
            {
                return Http::response(['data' => [['id' => '21', 'attributes' => [
                    'version' => '8.3', 'binary_name' => 'php8.3', 'patch_version' => '8.3.37',
                    'package_version' => '8.3.37-1', 'status' => 'installed',
                ]]]]);
            }
            if (str_ends_with($request->url(), '/servers/42') || str_contains($request->url(), '/servers/42?'))
            {
                return Http::response(['data' => ['id' => '42', 'attributes' => [
                    'name' => 'palacio', 'ip_address' => '192.0.2.8', 'ssh_port' => 22,
                    'is_ready' => true, 'connection_status' => 'successful',
                ]]]);
            }

            return Http::response(['data' => []]);
        });
        $this->loginAs('root');
        $this->get(route('server.show', $server))
            ->assertOk()
            ->assertSee('Este servidor necesita reiniciarse')
            ->assertSee('Reiniciar ahora')
            ->assertSee('Hay actualizaciones de PHP disponibles.')
            ->assertSee('Actualizar PHP 8.3')
            ->assertSee('Actualización disponible');
        $this->assertTrue($server->fresh()->data['reboot_required'] ?? false);
        $this->assertSame('8.3', $server->fresh()->data['php_updates'][0]['version'] ?? null);
        $this->get(route('server.index'))
            ->assertSee('Reinicio pendiente en palacio')
            ->assertSee('Actualización de PHP pendiente en palacio');
        $this->getJson(route('server.index', ['draw' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Reinicio')
            ->assertSee('PHP 8.3');
        $this->post(route('server.php-update', [$server->id, 21]))
            ->assertSessionHas('success');
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && $request->url() === self::URL.'/42/php/versions/21'
            && $request->hasHeader('Authorization', 'Bearer fake'));
    }
}
