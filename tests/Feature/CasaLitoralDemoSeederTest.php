<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Brand;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactInteraction;
use App\Models\ContactSentimentHistory;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Fare;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\OpportunityStage;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Prompt;
use App\Models\Task;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Finance\PaymentReportingCurrencyService;
use Carbon\Carbon;
use Database\Seeders\CasaLitoralDemoSeeder;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseDepartmentSeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTaxStatusTypeSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\List60StatusesSeeder;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\PaymentTypeSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Database\Seeders\SourceSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CasaLitoralDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_rebuilds_demo_as_a_multibrand_clothing_company(): void
    {
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'employee']);

        $this->seed([
            ModuleSeeder::class,
            CurrencySeeder::class,
            LanguageSeeder::class,
            ContactSentimentSeeder::class,
            ContactStatusSeeder::class,
            SourceSeeder::class,
            List60StatusesSeeder::class,
            PaymentTypeSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            EnterpriseTaxStatusTypeSeeder::class,
            EnterpriseDepartmentSeeder::class,
            InvoiceTypeSeeder::class,
            TaskStatusSeeder::class,
            ProjectStatusSeeder::class,
        ]);

        $owner = User::factory()->create([
            'email' => 'admin@growhit.net',
            'name' => 'Idóneo',
        ]);
        $owner->assignRole('admin');
        $team = Team::factory()->create([
            'name' => 'Demo',
            'user_id' => $owner->id,
            'personal_team' => false,
        ]);
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $owner->teams()->attach($team->id, ['role' => 'admin']);

        Contact::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Legacy',
            'surname' => 'Demo',
            'email' => 'legacy.demo@example.com',
            'status_id' => 1,
            'creator_id' => $owner->id,
        ]);

        $this->assertSame(0, OpportunityStage::query()->count());

        $this->seed(CasaLitoralDemoSeeder::class);

        $team->refresh();
        $this->assertSame('Valentina Ríos', $owner->fresh()->name);
        $this->assertSame(0, Contact::withoutGlobalScopes()->where('email', 'legacy.demo@example.com')->count());
        $this->assertGreaterThanOrEqual(5, Brand::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(100, Product::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(400, ProductVariant::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertTrue(
            Product::withoutGlobalScope('team')->where('team_id', $team->id)->whereNotNull('brand_id')->exists(),
        );
        $this->assertSame(
            0,
            Product::withoutGlobalScope('team')->where('team_id', $team->id)->where(function ($query)
            {
                $query->whereNull('barcode')->orWhere('barcode', '')->orWhereNull('oem')->orWhere('oem', '');
            })->count(),
        );
        $this->assertGreaterThanOrEqual(
            40,
            ContactInteraction::query()->whereHas('contact', fn ($query) => $query->where('team_id', $team->id))->count(),
        );
        $this->assertSame(
            Contact::withoutGlobalScopes()->where('team_id', $team->id)->count(),
            ContactSentimentHistory::query()->whereHas('contact', fn ($query) => $query->where('team_id', $team->id))->count(),
        );
        $this->assertSame(
            Contact::withoutGlobalScopes()->where('team_id', $team->id)->count(),
            DB::table('contact_category')->whereIn('contact_id', Contact::withoutGlobalScopes()->where('team_id', $team->id)->pluck('id'))->count(),
        );
        $this->assertGreaterThanOrEqual(3, Automation::withoutGlobalScope('team')->where('team_id', $team->id)->where('kind', 'funnel')->count());
        $this->assertGreaterThanOrEqual(3, Automation::withoutGlobalScope('team')->where('team_id', $team->id)->where('kind', 'action')->count());
        $this->assertGreaterThanOrEqual(4, Message::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(1, Prompt::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(8, Task::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertTrue(
            Contact::withoutGlobalScopes()->where('team_id', $team->id)->whereNotNull('user_id')->whereNotNull('valoration_id')->exists(),
        );
        $this->assertGreaterThanOrEqual(3, Fare::withoutGlobalScope('team')->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(
            8,
            DB::table('contact_absences')->where('team_id', $team->id)->count(),
        );
        $this->assertSame(
            0,
            Contact::withoutGlobalScopes()->where('team_id', $team->id)->where(function ($query)
            {
                $query->whereNull('country')->orWhere('country', '!=', 32);
            })->count(),
        );
        $this->assertTrue(
            ProductVariant::withoutGlobalScope('team')->where('team_id', $team->id)->where('manage_stock', true)->exists(),
        );
        $this->assertTrue(
            ProductVariant::withoutGlobalScope('team')->where('team_id', $team->id)->where('stock_quantity', 0)->exists(),
        );
        $this->assertGreaterThanOrEqual(18, EnterpriseOrganization::query()->where('team_id', $team->id)->count());
        $this->assertGreaterThanOrEqual(5, Ticket::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertTrue(OpportunityStage::query()->where('slug', 'proposal')->exists());
        $this->assertTrue(OpportunityStage::query()->where('slug', 'negotiation')->exists());
        $this->assertSame(2, Opportunity::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertSame(
            0,
            Opportunity::withoutGlobalScopes()->where('team_id', $team->id)->whereNull('opportunity_stage_id')->count(),
        );
        $this->assertGreaterThanOrEqual(40, Order::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertTrue(
            Order::withoutGlobalScopes()->where('team_id', $team->id)->where('notes', 'Presupuesto corporativo')->exists(),
        );
        $this->assertGreaterThanOrEqual(
            3,
            Contact::withoutGlobalScopes()->where('team_id', $team->id)->whereHas('status', fn ($query) => $query->where('name', 'Lead'))->count(),
        );
        $this->assertGreaterThanOrEqual(17, $team->users()->count());
        $this->assertGreaterThanOrEqual(4, CalendarEvent::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertTrue(
            CalendarEvent::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('title', 'Recorrido de áreas en vivo')
                ->where('start', '<=', now())
                ->where('end', '>=', now())
                ->exists(),
        );
        $this->assertGreaterThanOrEqual(
            18,
            TeamSnapshot::query()->where('team_id', $team->id)->where('type', TeamSnapshot::TYPE_GROWHIT_AVATAR)->count(),
        );
        $this->assertSame(0, Category::withoutGlobalScopes()->where('team_id', $team->id)->where('name', 'Web Development & Projects')->count());
        $this->assertTrue(Category::withoutGlobalScopes()->where('team_id', $team->id)->where('name', 'Venta mayorista')->exists());
        $this->assertSame(0, Enterprise::withoutGlobalScopes()->where('team_id', $team->id)->where('name', 'Acme Digital SL')->count());
        $this->assertTrue(Enterprise::withoutGlobalScopes()->where('team_id', $team->id)->where('name', 'Textil del Litoral SA')->exists());
        $this->assertGreaterThanOrEqual(5, Enterprise::withoutGlobalScopes()->where('team_id', $team->id)->where('status_id', 2)->count());
        $this->assertSame(8, EnterpriseDepartment::withoutGlobalScopes()->where('team_id', $team->id)->count());
        $this->assertSame('USD', app(PaymentReportingCurrencyService::class)->reportingCurrencyForTeam($team->fresh()));
        $this->assertSame(
            0,
            Invoice::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('number', 'like', 'HIST-%')
                ->where(function ($query)
                {
                    $query->whereNull('currency_id')->orWhere('currency_id', '!=', 840);
                })
                ->count(),
        );
        $this->assertSame(
            840,
            (int) PaymentAccount::withoutGlobalScopes()->where('team_id', $team->id)->value('currency_id'),
        );

        $historyDates = Invoice::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('number', 'like', 'HIST-%')
            ->pluck('date');
        $this->assertGreaterThan(0, $historyDates->count());
        $historyYears = $historyDates
            ->map(fn ($date) => (int) Carbon::parse($date)->year)
            ->unique()
            ->sort()
            ->values();
        $this->assertSame(
            [(int) Carbon::now()->year - CasaLitoralDemoSeeder::HISTORY_YEARS + 1, (int) Carbon::now()->year],
            $historyYears->all(),
        );
        $this->assertSame(
            0,
            EnterpriseDepartment::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->whereIn('name', ['Desarrollo', 'Técnica', 'Medio', 'Producto', 'Publicidad'])
                ->count(),
        );

        $this->actingAs($owner->fresh())
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('Oficina en vivo', false)
            ->assertSee('Valentina Ríos', false)
            ->assertSee('Sala de reuniones', false);

        $this->actingAs($owner->fresh());
        $this->assertEqualsCanonicalizing(
            [
                'Administración',
                'Atención al cliente',
                'Comercial',
                'Dirección',
                'Marketing',
                'Producción',
                'Recursos Humanos',
                'Tecnología',
            ],
            EnterpriseDepartment::query()->orderBy('name')->pluck('name')->all(),
        );

        $this->get(route('department.index'))
            ->assertOk()
            ->assertSee('Atención al cliente', false)
            ->assertSee('Administración', false)
            ->assertDontSee('Desarrollo', false)
            ->assertDontSee('Técnica', false);
    }
}
