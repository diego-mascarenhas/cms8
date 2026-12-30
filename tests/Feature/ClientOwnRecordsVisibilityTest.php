<?php

namespace Tests\Feature;

use App\Helpers\MenuHelper;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Module;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\ProjectStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientOwnRecordsVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
            ProjectStatusSeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'collaborator', 'guard_name' => 'web']);
    }

    public function test_client_menu_includes_own_projects_services_and_invoices(): void
    {
        [, $provider, $client] = $this->providerClientPair();

        $urls = collect(MenuHelper::filterMenuForUser(
            MenuHelper::getMenuConfig(),
            $client,
            $provider,
        )['menu'])->pluck('url')->filter()->all();

        $this->assertContains('project/list', $urls);
        $this->assertContains('service/list', $urls);
        $this->assertContains('invoice/list', $urls);
        $this->assertNotContains('payments', $urls);
        $this->assertNotContains('client/list', $urls);
    }

    public function test_client_can_open_lists_of_own_projects_services_and_invoices(): void
    {
        [$owner, $provider, $client, $ownEnterprise, $foreignEnterprise] = $this->recordsSetup();

        $this->actingAs($client)
            ->get(route('project-list'))
            ->assertOk();

        $this->actingAs($client)
            ->get(route('service-list'))
            ->assertOk()
            ->assertDontSee(__('Purchases'), false)
            ->assertDontSee(__('Profit'), false)
            ->assertDontSee(__('Create service'), false);

        $this->actingAs($client)
            ->get(route('invoice.index'))
            ->assertOk()
            ->assertDontSee('Crear factura', false)
            ->assertDontSee('Añadir gasto', false)
            ->assertSee('window.invoiceOperationFilter = "sell"', false);

        $this->actingAs($owner)
            ->get(route('invoice.index'))
            ->assertOk()
            ->assertSee('Crear factura', false);
    }

    public function test_client_only_sees_records_issued_to_their_enterprises(): void
    {
        [, , $client, $ownEnterprise, $foreignEnterprise] = $this->recordsSetup();

        $this->actingAs($client);

        $this->assertSame(
            ['Proyecto propio'],
            Project::query()->orderBy('id')->pluck('name')->all(),
        );
        $this->assertSame(
            ['Servicio propio'],
            Service::query()->orderBy('id')->pluck('description')->all(),
        );
        $this->assertSame(
            ['F-OWN'],
            Invoice::query()->orderBy('id')->pluck('number')->all(),
        );

        $this->get(route('project.show', Project::withoutGlobalScopes()->where('name', 'Proyecto propio')->value('id')))
            ->assertOk()
            ->assertSee('Proyecto propio', false);

        $this->get(route('project.show', Project::withoutGlobalScopes()->where('name', 'Proyecto ajeno')->value('id')))
            ->assertNotFound();

        $this->get(route('service.show', Service::withoutGlobalScopes()->where('description', 'Servicio propio')->value('id')))
            ->assertOk()
            ->assertSee('Servicio propio', false);

        $this->get(route('service.show', Service::withoutGlobalScopes()->where('description', 'Servicio ajeno')->value('id')))
            ->assertNotFound();

        $ownInvoiceId = Invoice::withoutGlobalScopes()->where('number', 'F-OWN')->value('id');
        $this->get(route('invoice.show', $ownInvoiceId))
            ->assertOk()
            ->assertSee('F-OWN', false)
            ->assertDontSee('View in Stripe', false);

        $this->get(route('invoice.show', Invoice::withoutGlobalScopes()->where('number', 'F-FOREIGN')->value('id')))
            ->assertNotFound();

        $this->get(route('invoice.show', Invoice::withoutGlobalScopes()->where('number', 'F-DRAFT')->value('id')))
            ->assertNotFound();

        $this->get(route('invoice.show', Invoice::withoutGlobalScopes()->where('number', 'F-BUY')->value('id')))
            ->assertNotFound();

        $this->assertSame($ownEnterprise->id, Invoice::withoutGlobalScopes()->where('number', 'F-OWN')->value('enterprise_id'));
        $this->assertSame($foreignEnterprise->id, Invoice::withoutGlobalScopes()->where('number', 'F-FOREIGN')->value('enterprise_id'));
    }

    public function test_client_cannot_run_staff_billing_actions(): void
    {
        [, , $client] = $this->recordsSetup();

        $this->actingAs($client)
            ->post(route('invoice.sync-inbound'))
            ->assertDeniedForBrowser();

        $this->actingAs($client)
            ->get(route('invoice.create'))
            ->assertDeniedForBrowser();

        $this->actingAs($client)
            ->get(route('payments.index'))
            ->assertDeniedForBrowser();
    }

    /**
     * @return array{0: User, 1: Team, 2: User, 3: Enterprise, 4: Enterprise}
     */
    private function recordsSetup(): array
    {
        [$owner, $provider, $client] = $this->providerClientPair();

        $ownEnterprise = $this->enterpriseFor($provider, $owner, $client, 'Empresa propia');
        $foreignEnterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'type_id' => 1,
            'name' => 'Empresa ajena',
            'code' => 'AJN002',
            'status_id' => 1,
            'creator_id' => $owner->id,
        ]);

        Project::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'enterprise_id' => $ownEnterprise->id,
            'name' => 'Proyecto propio',
            'responsible_id' => $owner->id,
            'status_id' => 9,
        ]);
        Project::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'enterprise_id' => $foreignEnterprise->id,
            'name' => 'Proyecto ajeno',
            'responsible_id' => $owner->id,
            'status_id' => 9,
        ]);

        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $ownEnterprise->id,
            'operation' => 'sell',
            'description' => 'Servicio propio',
            'data' => [],
            'currency_id' => 978,
            'price' => 100,
            'discount' => 0,
            'frequency' => 1,
            'status' => 1,
        ]);
        Service::withoutGlobalScopes()->create([
            'enterprise_id' => $foreignEnterprise->id,
            'operation' => 'sell',
            'description' => 'Servicio ajeno',
            'data' => [],
            'currency_id' => 978,
            'price' => 200,
            'discount' => 0,
            'frequency' => 1,
            'status' => 1,
        ]);

        $this->invoiceFor($provider, $ownEnterprise, 'F-OWN', 'sell', 2);
        $this->invoiceFor($provider, $foreignEnterprise, 'F-FOREIGN', 'sell', 2);
        $this->invoiceFor($provider, $ownEnterprise, 'F-DRAFT', 'sell', 9);
        $this->invoiceFor($provider, $ownEnterprise, 'F-BUY', 'buy', 2);

        return [$owner, $provider, $client, $ownEnterprise, $foreignEnterprise];
    }

    /**
     * @return array{0: User, 1: Team, 2: User}
     */
    private function providerClientPair(): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $provider = $owner->currentTeam;
        $owner->assignRole('admin');

        foreach (['services', 'projects', 'invoices'] as $key)
        {
            Module::query()->firstOrCreate(
                ['key' => $key],
                [
                    'name' => ucfirst($key),
                    'icon' => 'layout',
                    'description' => 'Test',
                    'is_core' => false,
                    'status' => 1,
                ],
            );
            $provider->enableModule($key);
        }

        $client = User::factory()->withPersonalTeam()->create();
        $client->assignRole('admin');
        $client->teams()->attach($provider->id, ['role' => 'client']);
        $client->forceFill(['current_team_id' => $provider->id])->save();

        Contact::withoutGlobalScopes()->create([
            'team_id' => $provider->id,
            'user_id' => $client->id,
            'email' => $client->email,
            'name' => 'Cliente',
            'surname' => 'Propio',
            'phone' => '34600000222',
            'creator_id' => $owner->id,
            'responsible_id' => $owner->id,
            'status_id' => 1,
            'country' => 724,
            'language' => 'es',
        ]);

        return [
            $owner->fresh(['currentTeam.modules', 'roles']),
            $provider->fresh('modules'),
            $client->fresh(['currentTeam.modules', 'roles', 'teams', 'contact']),
        ];
    }

    private function enterpriseFor(Team $team, User $owner, User $client, string $name): Enterprise
    {
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'name' => $name,
            'code' => 'OWN001',
            'status_id' => 1,
            'creator_id' => $owner->id,
        ]);

        $contact = Contact::withoutGlobalScopes()
            ->where('user_id', $client->id)
            ->where('team_id', $team->id)
            ->firstOrFail();
        $enterprise->contacts()->attach($contact->id);

        return $enterprise;
    }

    private function invoiceFor(Team $team, Enterprise $enterprise, string $number, string $operation, int $status): Invoice
    {
        return Invoice::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'enterprise_id' => $enterprise->id,
            'type_id' => 1,
            'operation' => $operation,
            'number' => $number,
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 50,
            'discount' => 0,
            'total_amount' => 50,
            'balance' => 50,
            'status' => $status,
        ]);
    }
}
