<?php

namespace Tests\Feature;

use App\Helpers\MenuHelper;
use App\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SentryIssuesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://de.sentry.io/api/0/organizations/demo/issues/';

    private const ISSUE = [
        'id' => '42', 'project' => ['id' => '123', 'slug' => 'cms8'], 'shortId' => 'CMS8-7',
        'title' => 'N+1 Query', 'culprit' => 'SyncWebDavDataJob', 'priority' => 'low',
        'lastSeen' => '2026-12-24T15:45:07Z', 'count' => '9',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function login(string $role = 'root', bool $enableDev = true): void
    {
        $this->seed(ModuleSeeder::class);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->firstOrFail()->id])->save();
        if ($enableDev)
        {
            $this->assertTrue($user->currentTeam->enableModule('dev'));
            $user->currentTeam->setSetting('sentry_organization', 'demo', ['group' => 'sentry']);
            $user->currentTeam->setSetting('sentry_api_token', 'test-token', ['group' => 'sentry', 'is_encrypted' => true]);
        }
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));
        $this->actingAs($user->refresh());
    }

    public function test_root_needs_the_module_on_the_current_team(): void
    {
        $this->login(enableDev: false);
        $user = auth()->user();
        $team = $user->currentTeam;
        $this->get(route('account.edit', $team))->assertOk()->assertSee('id="module_dev"', false)
            ->assertSee('Incidencias')->assertDontSee('Incidencias de Sentry');
        $menu = MenuHelper::filterMenuForUser(MenuHelper::getMenuConfig(), $user, $team);
        $this->assertNotContains('dev.issues.index', array_column($menu['menu'], 'slug'));
        $this->getJson('/dev/issues')->assertForbidden();
        $this->getJson('/dev/issues/42')->assertForbidden();
        $this->putJson('/dev/issues/42/resolve')->assertForbidden();
        $this->getJson('/dev/issues/42/markdown')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_admin_without_dev_permission_cannot_view_or_download_issues(): void
    {
        $this->login('admin');
        $user = auth()->user();
        $menu = MenuHelper::filterMenuForUser(MenuHelper::getMenuConfig(), $user, $user->currentTeam);
        $this->assertNotContains('dev.issues.index', array_column($menu['menu'], 'slug'));
        $this->getJson('/dev/issues')->assertForbidden();
        $this->getJson('/dev/issues/42/markdown')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_explicit_permission_controls_sidebar_and_download(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->login('admin');
        $user = auth()->user();
        $this->getJson('/dev/issues')->assertForbidden();
        $user->givePermissionTo('dev.list');
        $this->putJson('/dev/issues/42/resolve')->assertForbidden();
        Http::fake([
            self::URL.'42/' => Http::response(self::ISSUE),
            self::URL.'*' => Http::response([]),
        ]);

        $this->get('/dev/issues')->assertOk()->assertSee('ti ti-code')->assertSee('Incidencias')
            ->assertDontSee('Dev · Sentry')->assertDontSee('Incidencias abiertas de CMS8');
        $this->get('/dev/issues/42/markdown')->assertDownload('sentry-42.md');
        $user->revokePermissionTo('dev.list');
        $this->getJson('/dev/issues/42/markdown')->assertForbidden();
    }

    public function test_root_sees_open_issues_and_actions(): void
    {
        $this->login();
        $other = array_replace(self::ISSUE, ['id' => '43', 'shortId' => 'SHOP-2', 'project' => ['id' => '456', 'slug' => 'shop']]);
        Http::fake([self::URL.'*' => Http::response([self::ISSUE, $other], 200, [
            'Link' => '<https://de.sentry.io/>; rel="next"; results="true"; cursor="0:100:0"',
        ])]);

        $this->withSession(['locale' => 'es'])->get('/dev/issues')->assertOk()
            ->assertSee('Consulta los informes de las incidencias abiertas de tus proyectos.')
            ->assertSee('Acciones')->assertDontSee('Descargar .md')
            ->assertSee('href="'.route('dev.issues.show', 42).'"', false)
            ->assertSee('data-copy-report="'.route('dev.issues.download', 42).'"', false)
            ->assertSee('action="'.route('dev.issues.resolve', 42).'"', false)
            ->assertSee('sweetalert2/sweetalert2.js')->assertDontSee('window.confirm(')
            ->assertSeeInOrder(['Swal.fire(', 'Sí, marcar como resuelta', 'Cancelar', 'result.isConfirmed', 'this.submit()'])
            ->assertSee('/js/datatables/es.json')
            ->assertSee('table table-hover dt-responsive nowrap w-100')
            ->assertSee('<th class="text-center">Prioridad</th>', false)
            ->assertSee('<th class="text-center">Eventos</th>', false)
            ->assertSeeInOrder(['CMS8-7', 'SyncWebDavDataJob', '<td class="text-center">', 'Baja', '<td class="text-center">9</td>'], false)
            ->assertSee('SHOP-2')->assertSee('shop')->assertSee('/dev/issues/43/markdown')
            ->assertSee('/dev/issues/42/markdown')->assertSee('Siguiente bloque')->assertDontSee('test-token');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['project'] === '-1' && $request['query'] === 'is:unresolved');
    }

    public function test_detail_displays_the_report_without_executing_event_html(): void
    {
        $this->login();
        Http::fake([
            self::URL.'42/' => Http::response(self::ISSUE + ['metadata' => ['value' => '<script>bad()</script>']]),
            self::URL.'42/events/*' => Http::response([]),
        ]);

        $response = $this->get('/dev/issues/42')->assertOk()->assertViewIs('dev.show')
            ->assertSee('<h1>Diagnóstico de incidencia</h1>', false)->assertSee('CMS8-7')
            ->assertSeeInOrder(['Informe Markdown (.md)', 'Copiar Markdown', '<textarea id="report-markdown"'], false)
            ->assertSee('navigator.clipboard.writeText(source.value)')
            ->assertDontSee('<script>bad()</script>', false)->assertHeaderMissing('Content-Disposition');
        $response->assertSee('readonly>'.e($response->viewData('markdown')).'</textarea>', false);
    }

    public function test_resolving_updates_only_the_selected_issue_for_the_team(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->login('admin');
        auth()->user()->givePermissionTo(['dev.list', 'dev.resolve']);
        Http::fake([self::URL.'42/' => Http::response(self::ISSUE + ['status' => 'resolved'])]);

        $this->from('/dev/issues')->put('/dev/issues/42/resolve')->assertRedirect('/dev/issues')->assertSessionHas('issueSuccess');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->hasHeader('Authorization', 'Bearer test-token') && $request->data() === ['status' => 'resolved']);
    }

    public function test_resolution_failure_does_not_report_success(): void
    {
        $this->login();
        Http::fake([self::URL.'42/' => Http::sequence()->push('private', 403)->push(self::ISSUE + ['status' => 'unresolved'])]);
        $this->put('/dev/issues/42/resolve')->assertSessionHas('issueError', fn ($message) => str_contains($message, 'event:write'));
        $this->put('/dev/issues/42/resolve')->assertSessionHas('issueError')->assertSessionMissing('issueSuccess');
    }

    public function test_report_contains_only_selected_context_and_application_frames(): void
    {
        $this->login();
        Http::fake([
            self::URL.'42/' => Http::response(self::ISSUE + ['metadata' => ['value' => 'GET /qr?token=private']]),
            self::URL.'42/events/*' => Http::response([[
                'tags' => [['key' => 'environment', 'value' => 'local']],
                'entries' => [['type' => 'exception', 'data' => ['values' => [[
                    'type' => 'RuntimeException',
                    'stacktrace' => ['frames' => [
                        ['inApp' => false, 'filename' => 'vendor/example.php'],
                        ['inApp' => true, 'filename' => 'app/Jobs/Sync.php', 'lineNo' => 17, 'vars' => ['secret' => 'private']],
                    ]],
                ]]]]],
            ]]),
        ]);

        $this->get('/dev/issues/42/markdown')->assertDownload('sentry-42.md')
            ->assertSee('CMS8-7')->assertSee('local')->assertSee('app/Jobs/Sync.php:17')
            ->assertDontSee('private')->assertDontSee('vendor/example.php');
    }

    public function test_token_allows_exporting_another_accessible_project(): void
    {
        $this->login();
        Http::fake([
            self::URL.'42/' => Http::response(['project' => ['id' => '456', 'slug' => 'shop'], 'shortId' => 'SHOP-2'] + self::ISSUE),
            self::URL.'42/events/*' => Http::response([]),
        ]);
        $this->get('/dev/issues/42/markdown')->assertDownload('sentry-42.md')
            ->assertSee('Proyecto: shop')->assertDontSee('CMS8')->assertDontSee('test-token');
    }

    public function test_inaccessible_issue_does_not_fetch_events(): void
    {
        $this->login();
        Http::fake([self::URL.'42/' => Http::response([], 404)]);
        $this->getJson('/dev/issues/42/markdown')->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_missing_token_does_not_make_requests(): void
    {
        $this->login();
        $otherTeam = auth()->user()->currentTeam;
        $this->login();
        $this->assertNotSame($otherTeam->id, auth()->user()->current_team_id);
        auth()->user()->currentTeam->removeSetting('sentry_api_token');
        $this->get('/dev/issues')->assertOk()->assertSee('Falta configurar');
        $this->get('/dev/issues/42/markdown')->assertRedirect(route('dev.issues.index'));
        Http::assertNothingSent();
    }

    public function test_disabled_module_prevents_configuring_credentials(): void
    {
        $this->login('admin', false);
        $team = auth()->user()->currentTeam;
        $this->getJson(route('team-settings.edit', ['team' => $team, 'group' => 'sentry']))->assertForbidden();
        $this->putJson(route('team-settings.update', $team), [
            'sentry' => ['sentry_organization' => 'demo', 'sentry_api_token' => 'private'],
        ])->assertForbidden();
        $this->assertNull($team->fresh()->getSetting('sentry_api_token'));
    }

    public function test_team_settings_encrypt_token_and_preserve_it_on_blank_update(): void
    {
        $this->login('admin');
        $team = auth()->user()->currentTeam;
        $edit = route('team-settings.edit', ['team' => $team, 'group' => 'sentry']);
        $this->get(route('team-settings.index', $team))->assertOk()
            ->assertSeeInOrder(['Incidencias', 'Configura el acceso para consultar las incidencias de tus proyectos.', $edit]);
        $this->get($edit)->assertOk()->assertSee('sentry[sentry_api_token]', false)->assertDontSee('test-token');
        foreach (['replacement-token', ''] as $token)
        {
            $this->from($edit)->put(route('team-settings.update', $team), [
                'sentry' => ['sentry_organization' => 'second-org', 'sentry_api_token' => $token],
            ])->assertRedirect(route('team-settings.index', $team))->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $setting = $team->settings()->where('key', 'sentry_api_token')->firstOrFail();
        $this->assertTrue($setting->is_encrypted);
        $this->assertNotSame('replacement-token', $setting->getRawOriginal('value'));
        $this->assertArrayNotHasKey('value', $setting->toArray());
        $this->assertSame('replacement-token', $team->fresh()->getSetting('sentry_api_token'));

        $this->seed(RolesAndPermissionsSeeder::class);
        auth()->user()->givePermissionTo('dev.list');
        Http::fake(['https://de.sentry.io/api/0/organizations/second-org/issues/*' => Http::response([])]);
        $this->get('/dev/issues')->assertOk()->assertDontSee('replacement-token');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer replacement-token'));
    }

    public function test_invalid_organization_does_not_flash_token(): void
    {
        $this->login('admin');
        $this->put(route('team-settings.update', auth()->user()->currentTeam), [
            'sentry' => ['sentry_organization' => 'https://invalid.test', 'sentry_api_token' => 'private'],
        ])->assertSessionHasErrors('sentry.sentry_organization');
        $this->assertNull(session()->getOldInput('sentry.sentry_api_token'));
    }

    public function test_empty_list_is_distinct_from_api_failure(): void
    {
        $this->login();
        Http::fake([self::URL.'*' => Http::sequence()->push([])->push('private', 403)]);
        $this->get('/dev/issues')->assertOk()->assertSee('No hay incidencias');
        $this->get('/dev/issues')->assertOk()->assertSee('No se pudo consultar')->assertDontSee('private');
    }
}
