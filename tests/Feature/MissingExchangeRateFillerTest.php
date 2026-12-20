<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\Currency\MissingExchangeRateFiller;
use Carbon\Carbon;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MissingExchangeRateFillerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CurrencySeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_missing_ars_eur_rate_is_fetched_and_stored(): void
    {
        Http::fake([
            'api.bcra.gob.ar/*' => Http::response([
                'status' => 200,
                'metadata' => ['resultset' => ['count' => 1, 'offset' => 0, 'limit' => 1000]],
                'results' => [
                    ['fecha' => '2026-03-10', 'detalle' => [['codigoMoneda' => 'USD', 'tipoCotizacion' => 1500]]],
                ],
            ]),
            'api.frankfurter.dev/*' => Http::response([
                'base' => 'USD',
                'rates' => [
                    '2026-03-10' => ['EUR' => 0.86],
                ],
            ]),
        ]);

        app(MissingExchangeRateFiller::class)->ensure(
            'ARS',
            'EUR',
            Carbon::parse('2026-03-10'),
            Carbon::parse('2026-03-10'),
        );

        $this->assertSame('1500.00000000', ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->where('target_currency', 'ARS')
            ->whereDate('date', '2026-03-10')
            ->value('rate'));
        $this->assertSame('0.86000000', ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->where('target_currency', 'EUR')
            ->whereDate('date', '2026-03-10')
            ->value('rate'));
        $this->assertEqualsWithDelta(
            0.86 / 1500,
            ExchangeRate::rateOnOrBeforeDate('ARS', 'EUR', '2026-03-10'),
            0.0000001,
        );
    }

    public function test_projection_page_fills_missing_rates_and_hides_the_warning(): void
    {
        Http::fake([
            'api.bcra.gob.ar/*' => Http::response([
                'status' => 200,
                'metadata' => ['resultset' => ['count' => 1, 'offset' => 0, 'limit' => 1000]],
                'results' => [
                    ['fecha' => '2026-03-10', 'detalle' => [['codigoMoneda' => 'USD', 'tipoCotizacion' => 1500]]],
                ],
            ]),
            'api.frankfurter.dev/*' => Http::response([
                'base' => 'USD',
                'rates' => [
                    '2026-03-10' => ['EUR' => 0.86],
                ],
            ]),
        ]);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $team->setSetting('finance_reporting_currency', 'EUR', ['group' => 'finance']);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SA',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $arsId = Currency::query()->where('code', 'ARS')->value('id');

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => $arsId,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'S-ARS-1',
            'date' => '2026-03-10',
            'due_date' => '2026-03-25',
            'gross_amount' => 1500000,
            'discount' => 0,
            'total_amount' => 1500000,
            'balance' => 0,
            'status' => 2,
        ]);

        InvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'description' => 'Servicio',
            'quantity' => 1,
            'unit_price' => 1500000,
            'discount' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('finance-dashboard.projection', ['year' => 2026]))
            ->assertOk()
            ->assertDontSee(__('Exchange rates required'), false)
            ->assertDontSee('ARS->EUR', false);

        $this->assertTrue(ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->where('target_currency', 'ARS')
            ->whereDate('date', '2026-03-10')
            ->exists());
        $this->assertTrue(ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->where('target_currency', 'EUR')
            ->whereDate('date', '2026-03-10')
            ->exists());
    }
}
