<?php

namespace Tests\Feature\Api;

use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardDraftOverdueTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_dashboard_lists_overdue_usage_invoices_for_root(): void
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('root');

        $overdueTeam = Team::factory()->create([
            'name' => 'Cliente Vencido',
            'personal_team' => false,
        ]);
        $recentTeam = Team::factory()->create([
            'name' => 'Cliente Reciente',
            'personal_team' => false,
        ]);
        $draftTeam = Team::factory()->create([
            'name' => 'Cliente Borrador',
            'personal_team' => false,
        ]);

        $overdue = TeamUsageInvoice::factory()->create([
            'team_id' => $overdueTeam->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 4200,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_overdue',
            'issued_at' => now()->subDays(10),
            'period_to' => now()->subDays(10),
        ]);
        TeamUsageInvoice::factory()->create([
            'team_id' => $recentTeam->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 1800,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_recent',
            'issued_at' => now()->subDays(2),
            'period_to' => now()->subDays(2),
        ]);
        TeamUsageInvoice::factory()->create([
            'team_id' => $draftTeam->id,
            'status' => TeamUsageInvoice::STATUS_DRAFT,
            'billed_cents' => 900,
            'currency' => 'EUR',
            'stripe_invoice_id' => 'in_draft',
            'period_to' => now()->startOfMonth(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.overdue_count', 1)
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.open_count', 2);

        $overdueItems = collect($response->json('widgets.drafts.overdue_items'));

        $this->assertTrue($overdueItems->contains(fn (array $item): bool => (int) $item['id'] === (int) $overdue->id && $item['team_name'] === 'Cliente Vencido' && $item['status'] === 'Vencida'));
        $this->assertFalse($overdueItems->contains(fn (array $item): bool => $item['team_name'] === 'Cliente Reciente'));
        $this->assertFalse($overdueItems->contains(fn (array $item): bool => $item['team_name'] === 'Cliente Borrador'));
        $this->assertSame('42,00 EUR', $response->json('widgets.drafts.overdue_total_label'));
    }

    public function test_crm_dashboard_hides_overdue_invoices_from_non_root(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id, 'personal_team' => false]);
        $user->teams()->attach($team->id, ['role' => 'admin']);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts', null);
    }
}
