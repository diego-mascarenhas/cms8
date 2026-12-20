<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceSync;
use App\Models\Module;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentType;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinanceDashboardProjectionTest extends TestCase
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
    }

    public function test_projection_page_requires_authentication(): void
    {
        $this->get(route('finance-dashboard.projection'))
            ->assertRedirect();
    }

    public function test_authenticated_user_can_view_projection_report(): void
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

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'S-100',
            'date' => Carbon::now()->toDateString(),
            'due_date' => Carbon::now()->addDays(15)->toDateString(),
            'gross_amount' => 500,
            'discount' => 0,
            'total_amount' => 500,
            'balance' => 0,
            'status' => 2,
        ]);

        $this->actingAs($user)
            ->get(route('finance-dashboard.projection'))
            ->assertOk()
            ->assertSee(__('Financial projection report'), false)
            ->assertSee('id="projection-year"', false)
            ->assertSee('js-filter-select', false)
            ->assertDontSee(__('Financial assistant'), false)
            ->assertDontSee(__('Growth scenario'), false)
            ->assertDontSee(__('Totals converted to :currency using team reporting currency.', ['currency' => 'EUR']), false);
    }

    public function test_category_breakdown_links_to_category_invoiced_items(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();

        $module = Module::query()->create([
            'name' => 'Finance',
            'key' => 'finance-'.uniqid(),
            'icon' => 'ti-coin',
            'description' => null,
            'is_core' => false,
            'status' => 1,
        ]);

        $category = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Web Development & Projects',
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $year = (int) Carbon::now()->year;

        $invoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'S-200',
            'date' => Carbon::create($year, 5, 12)->toDateString(),
            'due_date' => Carbon::create($year, 5, 30)->toDateString(),
            'gross_amount' => 1200,
            'discount' => 0,
            'total_amount' => 1200,
            'balance' => 0,
            'status' => 2,
        ]);

        InvoiceItem::query()->create([
            'invoice_id' => $invoice->id,
            'category_id' => $category->id,
            'description' => 'Website redesign',
            'quantity' => 1,
            'unit_price' => 1200,
            'discount' => 0,
        ]);

        $uncategorizedInvoice = Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => 'buy',
            'number' => 'B-200',
            'date' => Carbon::create($year, 6, 8)->toDateString(),
            'due_date' => Carbon::create($year, 6, 30)->toDateString(),
            'gross_amount' => 300,
            'discount' => 0,
            'total_amount' => 300,
            'balance' => 0,
            'status' => 2,
        ]);

        InvoiceItem::query()->create([
            'invoice_id' => $uncategorizedInvoice->id,
            'category_id' => null,
            'description' => 'Misc expense',
            'quantity' => 1,
            'unit_price' => 300,
            'discount' => 0,
        ]);

        $this->actingAs($user)
            ->get(route('finance-dashboard.projection', ['year' => $year]))
            ->assertOk()
            ->assertSee('Web Development &amp; Projects', false)
            ->assertSee(route('categories.items', ['id' => $category->id]), false)
            ->assertSee('operation=sell', false)
            ->assertSee('month=0', false)
            ->assertSee('Sin categoría')
            ->assertSee('uncategorized=1', false);

        $this->actingAs($user)
            ->get(route('categories.items', [
                'id' => $category->id,
                'operation' => 'sell',
                'year' => $year,
                'month' => 0,
            ]))
            ->assertOk()
            ->assertSee('Acme SL')
            ->assertSee('1.200', false);
    }

    public function test_projection_page_eager_loads_invoice_book_relations_once(): void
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
            'country' => 'ES',
        ]);

        $billing = EnterpriseBillingAddress::query()->create([
            'enterprise_id' => $enterprise->id,
            'name' => 'Acme SL',
            'tax_status_type_id' => 1,
            'identification_number' => 'B12345678',
            'country' => 'ES',
            'status' => 1,
        ]);

        $currencyId = Currency::query()->where('code', 'EUR')->value('id');
        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'bank-eur',
            'name' => 'Cuenta EUR',
            'symbol' => '€',
            'currency_id' => $currencyId,
            'status' => 1,
        ]);
        $paymentType = PaymentType::query()->create([
            'name' => 'Transferencia',
        ]);

        $year = (int) Carbon::now()->year;

        foreach (['S-301', 'S-302', 'S-303'] as $index => $number)
        {
            $invoice = Invoice::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'enterprise_id' => $enterprise->id,
                'billing_id' => $billing->id,
                'currency_id' => $currencyId,
                'type_id' => 1,
                'operation' => $index === 2 ? 'buy' : 'sell',
                'number' => $number,
                'date' => Carbon::create($year, 3, 10 + $index)->toDateString(),
                'due_date' => Carbon::create($year, 3, 25)->toDateString(),
                'gross_amount' => 100,
                'discount' => 0,
                'total_amount' => 121,
                'balance' => 0,
                'status' => 2,
                'source_provider' => 'stripe',
                'source_reference_id' => 'in_'.$number,
            ]);

            InvoiceItem::query()->create([
                'invoice_id' => $invoice->id,
                'description' => 'Line '.$number,
                'quantity' => 1,
                'unit_price' => 100,
                'discount' => 0,
                'tax_percentage' => 21,
            ]);

            InvoiceSync::query()->create([
                'team_id' => $team->id,
                'provider' => 'stripe',
                'external_id' => 'in_'.$number,
                'number' => $number,
                'status' => 'paid',
                'currency' => 'eur',
                'total' => 121,
                'tax' => 21,
                'customer_name' => 'Acme SL',
            ]);

            Payment::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'enterprise_id' => $enterprise->id,
                'invoice_id' => $invoice->id,
                'transaction_type' => $index === 2 ? 'expense' : 'income',
                'date' => Carbon::create($year, 3, 12)->toDateString(),
                'account_id' => $account->id,
                'type_id' => $paymentType->id,
                'amount' => 121,
                'status' => 2,
            ]);
        }

        Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'billing_id' => $billing->id,
            'currency_id' => $currencyId,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => 'S-PRIOR',
            'date' => Carbon::create($year - 1, 6, 10)->toDateString(),
            'due_date' => Carbon::create($year - 1, 6, 25)->toDateString(),
            'gross_amount' => 80,
            'discount' => 0,
            'total_amount' => 80,
            'balance' => 0,
            'status' => 2,
        ]);

        $sql = [];
        DB::listen(function ($query) use (&$sql): void
        {
            $sql[] = $query->sql;
        });

        Model::preventLazyLoading();

        try
        {
            $this->actingAs($user)
                ->get(route('finance-dashboard.projection', ['year' => $year]))
                ->assertOk()
                ->assertSee(__('Financial projection report'), false);
        } finally
        {
            Model::preventLazyLoading(false);
        }

        $bookInvoiceLoads = collect($sql)->filter(
            fn (string $statement): bool => str_contains($statement, 'from "invoices"')
                && str_contains($statement, '"status" !=')
                && str_contains($statement, '"date"'),
        )->count();
        $itemLoads = collect($sql)->filter(
            fn (string $statement): bool => str_contains($statement, 'from "invoice_items"')
                && str_contains($statement, 'invoice_id'),
        )->count();
        $syncLoads = collect($sql)->filter(
            fn (string $statement): bool => str_contains($statement, 'from "invoice_syncs"'),
        )->count();

        $this->assertSame(1, $bookInvoiceLoads);
        $this->assertLessThanOrEqual(2, $itemLoads);
        $this->assertLessThanOrEqual(4, $syncLoads);
    }
}
