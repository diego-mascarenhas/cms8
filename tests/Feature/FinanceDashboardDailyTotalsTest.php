<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\FinanceDailyTotal;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\FinanceDailyTotalService;
use Carbon\Carbon;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinanceDashboardDailyTotalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            EnterpriseTaxStatusTypeSeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        Http::fake([
            'api.bcra.gob.ar/*' => Http::response(['status' => 500], 500),
            'api.frankfurter.dev/*' => Http::response(['message' => 'unavailable'], 500),
        ]);

        Carbon::setTestNow('2026-12-22 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_reads_stored_daily_totals_and_defaults_to_month(): void
    {
        [$user, $team, $enterprise] = $this->makeFinanceUser();
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-22', 800);
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-2', '2026-12-10', 200);
        $this->makeInvoice($team->id, $enterprise->id, 'buy', 'B-1', '2026-12-10', 50);
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-3', '2026-11-03', 100);
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'CN-1', '2026-12-11', 999, typeId: 2);

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026]))
            ->assertOk()
            ->assertSee(__('Monthly Income'), false)
            ->assertSee(__('Monthly Expenses'), false)
            ->assertSee(__('Monthly Profit'), false)
            ->assertSee('id="grain"', false)
            ->assertSee('aria-label="'.__('Year').'"', false)
            ->assertSee('aria-label="'.__('Period').'"', false)
            ->assertDontSee('for="year"', false)
            ->assertDontSee('for="grain"', false)
            ->assertSee('minimumResultsForSearch: Infinity', false)
            ->assertSee(__('Selected year').': 2026 · '.__('Month'), false)
            ->assertDontSee('Selected year:', false)
            ->assertSee('1.000', false)
            ->assertSee('1.100', false)
            ->assertSee('50', false);

        $this->assertSame(365, FinanceDailyTotal::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertEquals(800.0, (float) FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereDate('booked_on', '2026-12-22')
            ->value('income'));
        $this->assertEquals(0.0, (float) FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereDate('booked_on', '2026-12-11')
            ->value('income'));
    }

    public function test_dashboard_can_switch_to_day_and_week_grains(): void
    {
        [$user, $team, $enterprise] = $this->makeFinanceUser();
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-22', 800);
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-2', '2026-12-10', 200);

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'day']))
            ->assertOk()
            ->assertSee(__('Daily Income'), false)
            ->assertSee(__('Daily Profit'), false)
            ->assertSee('800', false)
            ->assertDontSee(__('Monthly Income'), false);

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'week']))
            ->assertOk()
            ->assertSee(__('Weekly Income'), false)
            ->assertSee(__('Weekly Profit'), false)
            ->assertSee('800', false);

        $series = app(FinanceDailyTotalService::class)->chartSeries($team, 2026, 'week');
        $week = collect($series)->firstWhere('key', '2026-12-21');
        $this->assertNotNull($week);
        $this->assertSame(800.0, $week['income']);
    }

    public function test_invalid_grain_falls_back_to_month(): void
    {
        [$user] = $this->makeFinanceUser();

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'year']))
            ->assertOk()
            ->assertSee(__('Monthly Income'), false);
    }

    public function test_dashboard_rebuilds_stored_totals_after_an_invoice_changes(): void
    {
        [$user, $team, $enterprise] = $this->makeFinanceUser();
        $invoice = $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-22', 800);

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'day']))
            ->assertOk()
            ->assertSee('800', false);

        $computedAt = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->min('computed_at');

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'day']))
            ->assertOk();

        $this->assertSame(
            (string) $computedAt,
            (string) FinanceDailyTotal::withoutGlobalScopes()->where('team_id', $team->id)->min('computed_at'),
        );

        Carbon::setTestNow('2026-12-22 12:05:00');
        $invoice->forceFill(['total_amount' => 950, 'gross_amount' => 950])->save();

        $this->actingAs($user)
            ->get(route('finance-dashboard.index', ['year' => 2026, 'grain' => 'day']))
            ->assertOk()
            ->assertSee('950', false);

        $this->assertEquals(950.0, (float) FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereDate('booked_on', '2026-12-22')
            ->value('income'));
    }

    public function test_rebuild_command_stores_daily_totals_for_a_team(): void
    {
        [, $team, $enterprise] = $this->makeFinanceUser();
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-22', 800);

        $this->artisan('finance:rebuild-daily-totals', [
            '--team' => $team->id,
            '--year' => 2026,
        ])->assertSuccessful();

        $this->assertSame(365, FinanceDailyTotal::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertEquals(800.0, (float) FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereDate('booked_on', '2026-12-22')
            ->value('income'));
    }

    /**
     * @return array{0: User, 1: Team, 2: Enterprise}
     */
    private function makeFinanceUser(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        return [$user, $team, $enterprise];
    }

    private function makeInvoice(
        int $teamId,
        int $enterpriseId,
        string $operation,
        string $number,
        string $date,
        float $amount,
        int $typeId = 1,
    ): Invoice {
        return Invoice::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $enterpriseId,
            'type_id' => $typeId,
            'operation' => $operation,
            'number' => $number,
            'date' => $date,
            'due_date' => $date,
            'gross_amount' => $amount,
            'discount' => 0,
            'total_amount' => $amount,
            'balance' => 0,
            'status' => 2,
        ]);
    }
}
