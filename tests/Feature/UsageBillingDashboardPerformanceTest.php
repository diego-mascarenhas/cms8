<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\TeamUsageInvoice;
use App\Models\TokenUsageLog;
use App\Models\User;
use App\Services\Billing\UsageBillingDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UsageBillingDashboardPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_query_count_stays_bounded_when_many_stripe_teams_have_no_usage(): void
    {
        $user = $this->rootUser();
        $this->actingAs($user);

        foreach (range(1, 12) as $index)
        {
            Team::factory()->create([
                'name' => 'Cliente Stripe '.$index,
                'personal_team' => false,
                'stripe_id' => 'cus_perf_'.$index,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $summary = app(UsageBillingDashboard::class)->summary(businessOnly: true);
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");

        $this->assertSame(0, $summary['live_count']);
        $this->assertStringNotContainsString('token_usage_logs', $sql);
        $this->assertStringNotContainsString('conversations', $sql);
        $this->assertLessThan(5, count(DB::getQueryLog()));
    }

    public function test_summary_still_lists_live_usage_for_a_team_with_token_consumption(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 27)->startOfDay());
        $user = $this->rootUser();
        $this->actingAs($user);
        $team = Team::factory()->create([
            'name' => 'Cliente Consumo',
            'personal_team' => false,
            'stripe_id' => 'cus_live_perf',
        ]);
        $log = TokenUsageLog::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'service' => 'ContactSentimentAnalysisService',
            'json_size' => 10,
            'toon_size' => 0,
            'json_tokens' => 1000000,
            'toon_tokens' => 0,
            'savings_percentage' => 0,
            'used_toon' => false,
        ]);
        $log->forceFill(['created_at' => now()->subDay()])->save();

        $before = app(UsageBillingDashboard::class)->summary(businessOnly: true);
        $this->assertSame(0, $before['live_count']);

        app(UsageBillingDashboard::class)->capture();
        $summary = app(UsageBillingDashboard::class)->summary(businessOnly: true);

        $this->assertGreaterThan(0, $summary['live_count']);
        $this->assertTrue(collect($summary['live_items'])->contains(
            fn (array $item): bool => (int) $item['team_id'] === (int) $team->id,
        ));
    }

    public function test_dashboard_read_uses_the_stored_snapshot(): void
    {
        $user = $this->rootUser();
        $this->actingAs($user);
        Team::factory()->create([
            'personal_team' => false,
            'stripe_id' => 'cus_cached',
        ]);

        app(UsageBillingDashboard::class)->capture();

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(UsageBillingDashboard::class)->summary(businessOnly: true);
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");

        $this->assertStringContainsString('team_snapshots', $sql);
        $this->assertStringNotContainsString('token_usage_logs', $sql);
        $this->assertSame(2, TeamSnapshot::query()->ofType(TeamSnapshot::TYPE_USAGE_BILLING_DASHBOARD)->count());
    }

    public function test_crm_dashboard_still_shows_drafts_after_the_faster_summary(): void
    {
        $user = $this->rootUser();
        $client = Team::factory()->create([
            'name' => 'Cliente Borrador Rapido',
            'personal_team' => false,
        ]);
        TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_DRAFT,
            'billed_cents' => 1500,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_fast_draft',
            'period_to' => now()->startOfMonth(),
        ]);

        app(UsageBillingDashboard::class)->capture();

        $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.items.0.team_name', 'Cliente Borrador Rapido');
    }

    private function rootUser(): User
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('root');

        return $user;
    }
}
