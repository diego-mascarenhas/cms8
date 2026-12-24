<?php

namespace Tests\Feature;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Team;
use App\Models\User;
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

class IncomeExpenseListPerformanceTest extends TestCase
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

    public function test_income_list_uses_stored_daily_totals_for_cards(): void
    {
        [$user, $team, $enterprise] = $this->makeBillingUser();
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-10', 800);
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-2', '2026-11-03', 200);

        $this->actingAs($user)
            ->get(route('income.index', ['vat_year' => 2026, 'vat_period' => 'm:12']))
            ->assertOk()
            ->assertSee('800', false)
            ->assertSee('1.000', false);
    }

    public function test_expense_list_uses_stored_daily_totals_for_cards(): void
    {
        [$user, $team, $enterprise] = $this->makeBillingUser();
        $this->makeInvoice($team->id, $enterprise->id, 'buy', 'B-1', '2026-12-10', 150);
        $this->makeInvoice($team->id, $enterprise->id, 'buy', 'B-2', '2026-11-03', 50);

        $this->actingAs($user)
            ->get(route('expense.index', ['vat_year' => 2026, 'vat_period' => 'm:12']))
            ->assertOk()
            ->assertSee('150', false)
            ->assertSee('200', false);
    }

    public function test_income_and_expense_datatable_ajax_skips_book_summaries(): void
    {
        [$user, $team, $enterprise] = $this->makeBillingUser();
        $this->makeInvoice($team->id, $enterprise->id, 'sell', 'S-1', '2026-12-10', 800);
        $this->makeInvoice($team->id, $enterprise->id, 'buy', 'B-1', '2026-12-10', 150);

        $headers = [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ];

        $this->actingAs($user)
            ->withHeaders($headers)
            ->get(route('income.index', ['draw' => 1, 'start' => 0, 'length' => 10]))
            ->assertOk()
            ->assertJsonStructure(['draw', 'recordsTotal', 'recordsFiltered', 'data']);

        $this->actingAs($user)
            ->withHeaders($headers)
            ->get(route('expense.index', ['draw' => 1, 'start' => 0, 'length' => 10]))
            ->assertOk()
            ->assertJsonStructure(['draw', 'recordsTotal', 'recordsFiltered', 'data']);
    }

    /**
     * @return array{0: User, 1: Team, 2: Enterprise}
     */
    private function makeBillingUser(): array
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
    ): Invoice {
        return Invoice::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'enterprise_id' => $enterpriseId,
            'type_id' => 1,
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
