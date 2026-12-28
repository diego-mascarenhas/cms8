<?php

namespace Tests\Feature\Api;

use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Models\TokenUsageLog;
use App\Models\User;
use App\Services\Billing\UsageBillingDashboard;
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

        app(UsageBillingDashboard::class)->capture();

        $response = $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.overdue_count', 1)
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.open_count', 2);

        $overdueItems = collect($response->json('widgets.drafts.overdue_items'));

        $this->assertTrue($overdueItems->contains(fn (array $item): bool => (int) $item['id'] === (int) $overdue->id && $item['team_name'] === 'Cliente Vencido' && $item['status'] === 'Vencida'));
        $this->assertSame($overdue->period_from?->toIso8601String(), $overdueItems->first()['period_from'] ?? null);
        $this->assertSame($overdue->period_to?->toIso8601String(), $overdueItems->first()['period_to'] ?? null);
        $this->assertFalse($overdueItems->contains(fn (array $item): bool => $item['team_name'] === 'Cliente Reciente'));
        $this->assertFalse($overdueItems->contains(fn (array $item): bool => $item['team_name'] === 'Cliente Borrador'));
        $this->assertSame('42,00 EUR', $response->json('widgets.drafts.overdue_total_label'));
        $this->assertNotEmpty($overdueItems->first()['invoice_url'] ?? null);
        $this->assertStringContainsString('in_overdue', (string) $overdueItems->first()['invoice_url']);
        $this->assertArrayNotHasKey('stripe_invoice_id', $overdueItems->first());
    }

    public function test_usage_card_separates_live_missing_drafts_and_actual_stripe_payment_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 27)->startOfDay());
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);
        $user = User::factory()->withPersonalTeam()->create();
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();
        $user->assignRole('root');
        $team = Team::factory()->create(['personal_team' => false, 'stripe_id' => 'cus_live']);
        foreach ([now()->subMonth(), now()->subDay()] as $date)
        {
            $log = TokenUsageLog::withoutGlobalScopes()->create([
                'team_id' => $team->id, 'service' => 'ContactSentimentAnalysisService',
                'json_size' => 10, 'toon_size' => 0, 'json_tokens' => 1000000,
                'toon_tokens' => 0, 'savings_percentage' => 0, 'used_toon' => false,
            ]);
            $log->forceFill(['created_at' => $date])->save();
        }

        foreach (['USD', 'EUR', 'GBP'] as $index => $currency)
        {
            $client = Team::factory()->create(['personal_team' => false]);
            $stripeId = 'in_paid_'.$index;
            TeamUsageInvoice::factory()->create([
                'team_id' => $client->id, 'stripe_invoice_id' => $stripeId,
                'status' => TeamUsageInvoice::STATUS_PAID, 'billed_cents' => 10097,
                'currency' => $currency, 'issued_at' => now()->subMonths(2),
            ]);
            $paidAt = now('Europe/Madrid')->startOfMonth()->subSeconds($index === 2 ? 0 : 1);
            InvoiceSync::query()->create([
                'team_id' => $client->id, 'provider' => 'stripe', 'external_id' => $stripeId,
                'status' => 'paid', 'paid' => true, 'currency' => $currency,
                'raw_payload' => ['status_transitions' => ['paid_at' => $paidAt->timestamp]],
            ]);
        }
        app(UsageBillingDashboard::class)->capture();

        $response = $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')->assertOk()
            ->assertJsonPath('widgets.drafts.live_count', 2)
            ->assertJsonPath('widgets.drafts.live_items.0.status', 'Sin borrador')
            ->assertJsonPath('widgets.drafts.live_items.1.status', 'En curso')
            ->assertJsonPath('widgets.drafts.live_items.0.invoice_url', null)
            ->assertJsonPath('widgets.drafts.live_items.1.invoice_url', null)
            ->assertJsonPath('widgets.drafts.paid_count', 2)
            ->assertJsonPath('widgets.drafts.draft_count', 0)
            ->assertJsonPath('widgets.drafts.total_label', '');
        $this->assertEqualsCanonicalizing(['100,97 EUR', '100,97 USD'], explode(' · ', $response->json('widgets.drafts.paid_total_label')));
        $this->assertDatabaseCount('team_usage_invoices', 3);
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
