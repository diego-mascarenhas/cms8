<?php

namespace Tests\Feature;

use App\Models\Module;
use App\Models\TokenUsageLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BillingIndexApiUsageWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_billing_index_shows_api_usage_widget_for_root_user(): void
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('root');
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        $response = $this->actingAs($user)->get(route('billing.index'));

        $response->assertOk();
        $response->assertSee('Uso de API & Ahorro', false);
        $response->assertSee('Llamadas', false);
    }

    public function test_billing_index_shows_api_usage_widget_for_admin_user(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        $response = $this->actingAs($user)->get(route('billing.index'));

        $response->assertOk();
        $response->assertSee('Uso de API & Ahorro', false);
    }

    /**
     * The widget is unreachable rather than hidden: billing itself is gated on admin/root
     * ({@see \App\Models\User::canAccessBilling}), so a user without either role never gets the page.
     */
    public function test_billing_index_is_denied_for_non_admin_roles(): void
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertDeniedForBrowser();
    }

    public function test_billing_index_wraps_api_usage_legend_labels(): void
    {
        $user = $this->billingAdmin();
        $team = $user->ownedTeams()->first();
        $insights = Module::query()->create([
            'name' => 'Team performance insights',
            'key' => 'insights-'.uniqid(),
            'icon' => 'ti-chart-bar',
            'is_core' => false,
            'status' => 1,
        ]);
        $invoices = Module::query()->create([
            'name' => 'Invoices',
            'key' => 'invoices-'.uniqid(),
            'icon' => 'ti-file-invoice',
            'is_core' => false,
            'status' => 1,
        ]);

        TokenUsageLog::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'module_id' => $insights->id,
            'service' => 'TeamPerformanceInsightService',
            'json_size' => 10,
            'toon_size' => 0,
            'json_tokens' => 8000,
            'toon_tokens' => 0,
            'savings_percentage' => 0,
            'used_toon' => false,
        ]);
        TokenUsageLog::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'module_id' => $invoices->id,
            'service' => 'InvoiceService',
            'json_size' => 10,
            'toon_size' => 0,
            'json_tokens' => 2000,
            'toon_tokens' => 0,
            'savings_percentage' => 0,
            'used_toon' => false,
        ]);
        TokenUsageLog::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'module_id' => null,
            'service' => 'AssistantChatService',
            'json_size' => 10,
            'toon_size' => 0,
            'json_tokens' => 1000,
            'toon_tokens' => 0,
            'savings_percentage' => 0,
            'used_toon' => false,
        ]);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('id="tokensByModuleLegend"', false)
            ->assertSee('d-flex flex-wrap justify-content-center gap-2', false)
            ->assertSee('Team performance insights', false)
            ->assertSee('Invoices', false)
            ->assertSee('Chat', false)
            ->assertDontSee('overflow-hidden" id="tokensByModuleChart"', false);
    }

    public function test_billing_index_hides_affiliates_section_when_team_was_referred(): void
    {
        $user = $this->billingAdmin();
        $team = $user->ownedTeams()->first();
        $team->forceFill(['referred_by' => 'cus_some_referrer'])->save();

        $response = $this->actingAs($user)->get(route('billing.index'));

        $response->assertOk();
        $response->assertDontSee('Invitaciones enviadas', false);
        $response->assertDontSee('Como referidor', false);
    }

    public function test_billing_index_shows_affiliates_section_without_affiliates_module(): void
    {
        $user = $this->billingAdmin();

        $response = $this->actingAs($user)->get(route('billing.index'));

        $response->assertOk();
        $response->assertSee('Invitaciones enviadas', false);
    }

    private function billingAdmin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        return $user;
    }
}
