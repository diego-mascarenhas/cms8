<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Analytics\Facades\Analytics;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardCtaAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_dashboard_includes_cta_and_lead_counts_from_analytics_events(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('analytics_property_id', '123456789', ['group' => 'analytics', 'is_encrypted' => false]);
        $team->setSetting('analytics_credentials_json', json_encode(['type' => 'service_account']), ['group' => 'analytics', 'is_encrypted' => true]);

        Analytics::fake(collect([
            [
                'eventName' => 'cta_click',
                'eventCount' => 12,
                'customEvent:event_label' => 'demo',
            ],
            [
                'eventName' => 'cta_click',
                'eventCount' => 4,
                'customEvent:event_label' => 'how_it_works',
            ],
            [
                'eventName' => 'generate_lead',
                'eventCount' => 2,
                'customEvent:event_label' => 'demo_form',
            ],
            [
                'eventName' => 'page_view',
                'eventCount' => 80,
            ],
        ]));

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.analytics.cta_clicks', 16)
            ->assertJsonPath('widgets.analytics.leads', 2)
            ->assertJsonPath('widgets.analytics.cta_labels.0.label', 'demo')
            ->assertJsonPath('widgets.analytics.cta_labels.0.clicks', 12)
            ->assertJsonPath('widgets.analytics.cta_labels.1.label', 'how_it_works')
            ->assertJsonPath('widgets.analytics.lead_labels.0.label', 'demo_form')
            ->assertJsonPath('widgets.analytics.lead_labels.0.clicks', 2);
    }

    public function test_crm_dashboard_ignores_analytics_rows_without_event_fields(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->currentTeam ?? $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $team->setSetting('analytics_property_id', '123456789', ['group' => 'analytics', 'is_encrypted' => false]);
        $team->setSetting('analytics_credentials_json', json_encode(['type' => 'service_account']), ['group' => 'analytics', 'is_encrypted' => true]);

        Analytics::fake(collect([
            [
                'date' => now()->subDay(),
                'activeUsers' => 15,
                'screenPageViews' => 30,
            ],
        ]));

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.analytics.cta_clicks', 0)
            ->assertJsonPath('widgets.analytics.leads', 0)
            ->assertJsonPath('widgets.analytics.cta_labels', [])
            ->assertJsonPath('widgets.analytics.lead_labels', []);
    }
}
