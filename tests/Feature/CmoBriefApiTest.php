<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CmoBriefLauncher;
use App\Services\Marketing\CmoBriefService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Analytics\Facades\Analytics;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CmoBriefApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);
    }

    public function test_cmo_brief_starts_in_background_and_status_returns_analysis(): void
    {
        $user = $this->makeAdminUser();
        $team = $user->currentTeam;
        $year = (int) now()->year;
        $token = $user->createToken('cmo-api')->plainTextToken;

        $launcher = $this->createMock(CmoBriefLauncher::class);
        $launcher->expects($this->once())->method('start')->with($team->id, $year);
        $this->app->instance(CmoBriefLauncher::class, $launcher);

        $this->withToken($token)
            ->postJson('/api/strategy/cmo-brief', ['year' => $year])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('started', true)
            ->assertJsonPath('run.state', 'running');

        $this->withToken($token)
            ->getJson('/api/strategy/cmo-status?year='.$year)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('run.state', 'running')
            ->assertJsonPath('analysis', null)
            ->assertJsonPath('analytics', null)
            ->assertJsonStructure(['mix' => ['income', 'margin_percent', 'products', 'repeat_clients', 'single_clients']]);

        $team->setSetting('marketing_cmo_brief_'.$year, [
            'situation' => 'Cartera B2B en España.',
            'dafo' => [
                'fortalezas' => 'Clientes que repiten',
                'debilidades' => 'Poca conversión',
                'oportunidades' => 'Leads abiertos',
                'amenazas' => 'Un solo mercado',
            ],
            'icp' => 'Empresas en España.',
            'buyer_persona' => 'Responsable de marketing.',
            'brief' => 'Resumen CMO de prueba',
            'generated_at' => now()->toIso8601String(),
        ], [
            'type' => 'json',
            'group' => 'marketing',
        ]);

        $team->setSetting('marketing_cmo_run_'.$year, [
            'state' => 'done',
            'phase' => 'done',
            'started_at' => now()->toIso8601String(),
        ], [
            'type' => 'json',
            'group' => 'marketing',
        ]);

        $this->withToken($token)
            ->getJson('/api/strategy/cmo-status?year='.$year)
            ->assertOk()
            ->assertJsonPath('run.state', 'done')
            ->assertJsonPath('analysis.brief', 'Resumen CMO de prueba')
            ->assertJsonPath('analysis.dafo.fortalezas', 'Clientes que repiten')
            ->assertJsonPath('analysis.icp', 'Empresas en España.')
            ->assertJsonPath('canvas.partners.0', __('app.cmo_bmc_no_partners'));

        $this->assertSame('done', app(CmoBriefService::class)->runStatus($team->fresh(), $year)['state']);
    }

    public function test_cmo_status_is_isolated_per_team(): void
    {
        $userA = $this->makeAdminUser();
        $userB = $this->makeAdminUser();
        $year = (int) now()->year;

        $userB->currentTeam->setSetting('marketing_cmo_brief_'.$year, [
            'situation' => 'Secreto otro equipo',
            'brief' => 'Brief ajeno',
            'generated_at' => now()->toIso8601String(),
        ], [
            'type' => 'json',
            'group' => 'marketing',
        ]);

        $tokenA = $userA->createToken('cmo-api')->plainTextToken;

        $this->withToken($tokenA)
            ->getJson('/api/strategy/cmo-status?year='.$year)
            ->assertOk()
            ->assertJsonPath('analysis', null);
    }

    public function test_cmo_status_includes_dashboard_google_analytics(): void
    {
        $user = $this->makeAdminUser();
        $team = $user->currentTeam;
        $year = (int) now()->year;
        $team->setSetting('analytics_property_id', '123456789', ['group' => 'analytics', 'is_encrypted' => false]);
        $team->setSetting('analytics_credentials_json', json_encode(['type' => 'service_account']), ['group' => 'analytics', 'is_encrypted' => true]);

        Analytics::fake(collect([
            [
                'date' => Carbon::today()->subDay(),
                'activeUsers' => 15,
                'screenPageViews' => 30,
                'pageTitle' => 'Pricing',
                'fullPageUrl' => 'example.com/pricing',
                'country' => 'Argentina',
                'newVsReturning' => 'returning',
            ],
            [
                'date' => Carbon::today()->subDays(2),
                'activeUsers' => 10,
                'screenPageViews' => 25,
                'pageTitle' => 'Home',
                'fullPageUrl' => 'example.com/',
                'country' => 'Spain',
                'newVsReturning' => 'new',
            ],
        ]));

        $this->withToken($user->createToken('cmo-api')->plainTextToken)
            ->getJson('/api/strategy/cmo-status?year='.$year)
            ->assertOk()
            ->assertJsonPath('analytics.totals.visitors', 25)
            ->assertJsonPath('analytics.totals.page_views', 55)
            ->assertJsonPath('analytics.totals.new_users', 10)
            ->assertJsonPath('analytics.totals.returning_users', 15)
            ->assertJsonPath('analytics.top_pages.0.title', 'Pricing')
            ->assertJsonPath('analytics.top_countries.0.country', 'Argentina');
    }

    private function makeAdminUser(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }
}
