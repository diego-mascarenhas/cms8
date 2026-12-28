<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use App\Services\Billing\UsageBillingDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UsageBillingDashboardSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_reads_the_snapshot_and_ignores_invoices_created_afterwards(): void
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('root');
        $client = Team::factory()->create([
            'name' => 'Cliente Snapshot',
            'personal_team' => false,
        ]);
        TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_DRAFT,
            'billed_cents' => 2500,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_snapshot_draft',
            'period_to' => now()->startOfMonth(),
        ]);

        $this->artisan('billing:capture-usage-dashboard-snapshots')->assertSuccessful();

        TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_DRAFT,
            'billed_cents' => 9900,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_after_snapshot',
            'period_from' => now()->subMonths(2)->startOfMonth(),
            'period_to' => now()->subMonth()->startOfMonth(),
        ]);

        $this->actingAs($user)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.items.0.team_name', 'Cliente Snapshot');

        $this->assertSame(2, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_USAGE_BILLING_DASHBOARD)->count());
        $this->assertSame(
            1,
            app(UsageBillingDashboard::class)->summary(businessOnly: true)['draft_count'],
        );
    }
}
