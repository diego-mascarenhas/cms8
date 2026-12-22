<?php

namespace Tests\Feature;

use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use App\Services\Billing\TeamSaasInvoiceHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BillingIndexInvoiceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_billing_index_shows_owner_invoice_from_local_sync_when_stripe_customer_is_unavailable(): void
    {
        [$owner, $team] = $this->billingAdminTeam('cus_team_owner_invoice');

        InvoiceSync::query()->create([
            'team_id' => $team->id,
            'provider' => 'stripe',
            'external_id' => 'in_owner_open_001',
            'customer_id' => 'cus_team_owner_invoice',
            'number' => '0005-1369',
            'status' => 'open',
            'currency' => 'ars',
            'amount_due' => 1226763,
            'total' => 1226763,
            'paid' => false,
            'invoice_created_at' => '2026-12-17 13:12:10',
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/owner-open',
            'invoice_pdf' => 'https://pay.stripe.com/invoice/owner-open/pdf',
        ]);

        $response = $this->actingAs($owner)->get(route('billing.index'));

        $response->assertOk();
        $response->assertSee('0005-1369', false);
        $response->assertSee('Pendiente', false);
        $response->assertDontSee('No hay facturas disponibles', false);
    }

    public function test_billing_index_shows_owner_invoice_synced_on_the_seller_team(): void
    {
        [$owner, $team] = $this->billingAdminTeam('cus_dual_identity_owner');
        $seller = Team::factory()->create(['stripe_id' => 'cus_seller_account']);

        InvoiceSync::query()->create([
            'team_id' => $seller->id,
            'provider' => 'stripe',
            'external_id' => 'in_dual_identity_open',
            'customer_id' => 'cus_dual_identity_owner',
            'number' => '0005-1369',
            'status' => 'open',
            'currency' => 'ars',
            'amount_due' => 1226763,
            'total' => 1226763,
            'paid' => false,
            'invoice_created_at' => '2026-12-17 13:12:10',
        ]);

        $this->actingAs($owner)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('0005-1369', false);
    }

    public function test_billing_index_does_not_show_another_customers_invoice(): void
    {
        [$owner] = $this->billingAdminTeam('cus_seller_account');

        InvoiceSync::query()->create([
            'team_id' => $owner->currentTeam->id,
            'provider' => 'stripe',
            'external_id' => 'in_other_client',
            'customer_id' => 'cus_other_client',
            'number' => '0005-9999',
            'status' => 'open',
            'currency' => 'eur',
            'amount_due' => 21.99,
            'total' => 21.99,
            'paid' => false,
            'invoice_created_at' => '2026-12-01 10:00:00',
        ]);

        $this->actingAs($owner)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertDontSee('0005-9999', false)
            ->assertSee('No hay facturas disponibles', false);
    }

    public function test_billing_index_shows_current_usage_including_transcription_and_prospecting(): void
    {
        [$owner] = $this->billingAdminTeam('cus_usage_preview_owner');

        $response = $this->actingAs($owner)->get(route('billing.index'));

        $response->assertOk();
        $response->assertSee('Consumo del periodo', false);
        $response->assertSee('Transcripción', false);
        $response->assertSee('Prospección', false);
        $response->assertSee('Almacenamiento', false);
        $response->assertSee('Reconocimiento de voz', false);
        $response->assertDontSee('Coste', false);
        $response->assertDontSee('Markup', false);
    }

    public function test_billing_index_includes_issued_usage_invoice_in_history(): void
    {
        [$owner, $team] = $this->billingAdminTeam('cus_usage_invoice_owner');

        TeamUsageInvoice::factory()->create([
            'team_id' => $team->id,
            'stripe_invoice_id' => 'in_usage_cycle_001',
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 4320,
            'currency' => 'USD',
            'issued_at' => '2026-12-01 00:00:00',
            'period_from' => '2026-11-01 00:00:00',
            'period_to' => '2026-12-01 00:00:00',
        ]);

        $this->actingAs($owner)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Consumo 01/11/2026', false)
            ->assertDontSee('No hay facturas disponibles', false);
    }

    public function test_invoice_history_deduplicates_the_same_stripe_invoice_across_teams(): void
    {
        [, $team] = $this->billingAdminTeam('cus_dedupe_owner');
        $seller = Team::factory()->create();

        foreach ([$team->id, $seller->id] as $teamId)
        {
            InvoiceSync::query()->create([
                'team_id' => $teamId,
                'provider' => 'stripe',
                'external_id' => 'in_dedupe_001',
                'customer_id' => 'cus_dedupe_owner',
                'number' => '0005-1369',
                'status' => 'open',
                'currency' => 'ars',
                'amount_due' => 1226763,
                'total' => 1226763,
                'paid' => false,
                'invoice_created_at' => '2026-12-17 13:12:10',
            ]);
        }

        $invoices = app(TeamSaasInvoiceHistoryService::class)->forTeam($team);

        $this->assertCount(1, $invoices);
        $this->assertSame('0005-1369', $invoices->first()->number);
        $this->assertSame(122676300, $invoices->first()->amount_cents);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function billingAdminTeam(string $stripeId): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');
        $team = $user->ownedTeams()->first();
        $team->forceFill(['stripe_id' => $stripeId])->save();
        $user->forceFill(['current_team_id' => $team->id])->save();

        return [$user->fresh(), $team->fresh()];
    }
}
