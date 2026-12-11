<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ServiceFormCategorySelectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            CurrencySeeder::class,
        ]);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_service_create_form_uses_modal_style_category_select(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $module = Module::query()->create([
            'name' => 'Services',
            'key' => 'services',
            'icon' => 'ti-server',
            'description' => null,
            'is_core' => false,
            'status' => 1,
        ]);

        $root = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Emailer',
            'parent_id' => null,
            'status' => 1,
        ]);

        $child = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'SMTP Certificado',
            'parent_id' => $root->id,
            'status' => 1,
        ]);

        $grandChild = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'SMTP Nested',
            'parent_id' => $child->id,
            'status' => 1,
        ]);

        $leaf = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Hosting Enthusiast',
            'parent_id' => $root->id,
            'status' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('service.create'))
            ->assertOk()
            ->assertSee('text-muted fw-light', false)
            ->assertSee('mb-1 mt-3', false)
            ->assertSee('id="category_id"', false)
            ->assertSee('select2-service-category', false)
            ->assertSee('data-module-key="services"', false)
            ->assertSee('value="'.$leaf->id.'"', false)
            ->assertSee('Hosting Enthusiast')
            ->assertSee('value="'.$grandChild->id.'"', false)
            ->assertSee('SMTP Certificado › SMTP Nested')
            ->assertSee('Sin categoría')
            ->assertSee('initServiceCategorySelect', false);
    }

    public function test_module_options_includes_nested_categories_under_root_group(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $module = Module::query()->create([
            'name' => 'Services',
            'key' => 'services',
            'icon' => 'ti-server',
            'description' => null,
            'is_core' => false,
            'status' => 1,
        ]);

        $root = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Emailer',
            'parent_id' => null,
            'status' => 1,
        ]);

        $child = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'SMTP Certificado',
            'parent_id' => $root->id,
            'status' => 1,
        ]);

        $grandChild = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'SMTP Nested',
            'parent_id' => $child->id,
            'status' => 1,
        ]);

        $response = $this->actingAs($user)
            ->getJson(route('categories.module-options', ['module_key' => 'services']))
            ->assertOk();

        $groups = $response->json('groups');
        $emailerGroup = collect($groups)->firstWhere('label', 'Emailer');

        $this->assertNotNull($emailerGroup);
        $this->assertSame('group', $emailerGroup['type']);

        $labels = collect($emailerGroup['options'])->pluck('label')->all();
        $this->assertContains('SMTP Certificado', $labels);
        $this->assertContains('SMTP Certificado › SMTP Nested', $labels);
        $this->assertContains($grandChild->id, collect($emailerGroup['options'])->pluck('id')->all());
    }

    public function test_service_edit_form_keeps_selected_nested_category(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $module = Module::query()->create([
            'name' => 'Services',
            'key' => 'services',
            'icon' => 'ti-server',
            'description' => null,
            'is_core' => false,
            'status' => 1,
        ]);

        $root = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Hosting',
            'parent_id' => null,
            'status' => 1,
        ]);

        $category = Category::factory()->create([
            'team_id' => $team->id,
            'module_id' => $module->id,
            'name' => 'Cloud Starter',
            'parent_id' => $root->id,
            'status' => 1,
        ]);

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Acme SL',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'category_id' => $category->id,
            'operation' => 'sell',
            'description' => 'Cloud plan',
            'data' => [],
            'currency_id' => 1,
            'price' => 10,
            'discount' => 0,
            'frequency' => 1,
            'next_billing' => now()->addMonth(),
            'responsible_id' => $user->id,
            'status' => 4,
        ]);

        $this->actingAs($user)
            ->get(route('service.edit', $service->id))
            ->assertOk()
            ->assertSee('select2-service-category', false)
            ->assertSee('value="'.$category->id.'"', false)
            ->assertSee('selected', false)
            ->assertSee('Cloud Starter');
    }

    public function test_service_show_is_a_simple_detail(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Clean Up',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'operation' => 'sell',
            'description' => 'Actualizado 12/2025',
            'data' => [],
            'currency_id' => 1,
            'price' => 21.99,
            'discount' => 0,
            'frequency' => 1,
            'responsible_id' => $user->id,
            'status' => 4,
        ]);

        $this->actingAs($user)
            ->get(route('service.show', $service->id))
            ->assertOk()
            ->assertSee('Actualizado 12/2025')
            ->assertSee('Clean Up')
            ->assertSee('Mensual')
            ->assertSee('21.99')
            ->assertSee('Activo')
            ->assertSee(route('client.show', $enterprise->id), false)
            ->assertSee(route('service.edit', $service->id), false)
            ->assertDontSee('Created on')
            ->assertDontSee('Last updated')
            ->assertDontSee('View Responsible')
            ->assertDontSee('Overview')
            ->assertDontSee('social-label.png', false);
    }

    public function test_service_show_links_to_associated_cpanel_hosting_detail(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Cliente Hosting',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'enterprise_id' => $enterprise->id,
            'operation' => 'sell',
            'description' => 'Hosting cliente.test',
            'data' => [],
            'currency_id' => 1,
            'price' => 10,
            'discount' => 0,
            'frequency' => 1,
            'responsible_id' => $user->id,
            'status' => 4,
        ]);

        $server = Server::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'cPanel',
            'server_url' => 'cpanel.test',
            'username' => 'root',
            'control_panel' => 'cpanel',
            'encrypted_token' => 'secret',
            'success' => true,
            'status_id' => 1,
        ]);

        $domain = Domain::query()->create([
            'domain' => 'cliente.test',
            'server_id' => $server->id,
            'service_id' => $service->id,
            'username' => 'cliente',
            'plan' => 'default',
            'suspended' => false,
        ]);

        $this->actingAs($user)
            ->get(route('service.show', $service->id))
            ->assertOk()
            ->assertSee('Hosting')
            ->assertSee(route('domain.show', $domain->id), false);
    }

    public function test_service_form_lists_only_subscriptions_linked_to_the_enterprise(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $actibiz = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'name' => 'Actibiz',
            'code' => 'cus_actibiz',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        ServiceSync::query()->create([
            'stripe_id' => 'sub_actibiz',
            'team_id' => $team->id,
            'provider' => 'stripe',
            'customer_id' => 'cus_actibiz',
            'customer_name' => 'Actibiz',
            'plan_name' => 'Hosting Explorer',
            'status' => 'active',
        ]);
        $foreign = ServiceSync::query()->create([
            'stripe_id' => 'sub_otra',
            'team_id' => $team->id,
            'provider' => 'stripe',
            'customer_id' => 'cus_otra',
            'customer_name' => 'Otra Empresa',
            'plan_name' => 'Dominio',
            'status' => 'canceled',
        ]);

        $html = $this->actingAs($user)
            ->get(route('service.create', ['enterprise_id' => $actibiz->id]))
            ->assertOk()
            ->assertSee('subscriptionMatches', false)
            ->getContent();

        preg_match_all('/<option[^>]*>([^<]*)<\/option>/', $html, $options);
        $labels = $options[1];

        $this->assertTrue(collect($labels)->contains(fn (string $label): bool => str_contains($label, 'Actibiz — Hosting Explorer (active)')));
        $this->assertFalse(collect($labels)->contains(fn (string $label): bool => str_contains($label, 'Otra Empresa')));

        $this->actingAs($user)
            ->from(route('service.create', ['enterprise_id' => $actibiz->id]))
            ->post(route('service.store'), [
                'enterprise_id' => $actibiz->id,
                'subscription_id' => $foreign->id,
                'operation' => 'sell',
                'status' => 4,
            ])
            ->assertSessionHasErrors('subscription_id');
    }
}
