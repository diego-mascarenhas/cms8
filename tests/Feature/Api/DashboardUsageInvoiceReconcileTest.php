<?php

namespace Tests\Feature\Api;

use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use App\Models\TeamUsageInvoice;
use App\Models\User;
use App\Services\Billing\UsageBillingDashboard;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\InvoiceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardUsageInvoiceReconcileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
            InvoiceTypeSeeder::class,
            CurrencySeeder::class,
        ]);
    }

    public function test_numbered_stripe_draft_stays_in_drafts_even_if_usage_row_was_marked_open(): void
    {
        [$user, $seller] = $this->rootUserWithSellerTeam();
        $client = Team::factory()->create([
            'name' => 'Respuestos AV',
            'personal_team' => false,
        ]);
        $stripeId = 'in_numbered_draft';

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 10097,
            'currency' => 'USD',
            'stripe_invoice_id' => $stripeId,
            'issued_at' => now(),
            'period_from' => now()->subMonth(),
            'period_to' => now(),
        ]);

        InvoiceSync::query()->create([
            'team_id' => $seller->id,
            'provider' => 'stripe',
            'external_id' => $stripeId,
            'status' => 'draft',
            'paid' => false,
            'number' => null,
        ]);

        $this->createSellerInvoice($seller, $stripeId, 9, 'STR-YNUBF5SW');

        app(UsageBillingDashboard::class)->capture();

        $response = $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.open_count', 0)
            ->assertJsonPath('widgets.drafts.overdue_count', 0);

        $drafts = collect($response->json('widgets.drafts.items'));

        $this->assertTrue($drafts->contains(fn (array $item): bool => (int) $item['id'] === (int) $usage->id && $item['team_name'] === 'Respuestos AV' && $item['amount'] === '100,97 USD'));
        $this->assertSame(TeamUsageInvoice::STATUS_DRAFT, $usage->fresh()->status);
    }

    public function test_numbered_local_draft_without_stripe_sync_returns_to_drafts(): void
    {
        [$user, $seller] = $this->rootUserWithSellerTeam();
        $client = Team::factory()->create([
            'name' => 'Growhit Cliente',
            'personal_team' => false,
        ]);
        $stripeId = 'in_local_numbered_draft';

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 10097,
            'currency' => 'USD',
            'stripe_invoice_id' => $stripeId,
            'issued_at' => now(),
        ]);

        $this->createSellerInvoice($seller, $stripeId, 9, 'STR-YNUBF5SW');

        app(UsageBillingDashboard::class)->capture();

        $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.draft_count', 1)
            ->assertJsonPath('widgets.drafts.open_count', 0);

        $this->assertSame(TeamUsageInvoice::STATUS_DRAFT, $usage->fresh()->status);
    }

    public function test_archived_local_draft_is_removed_from_overdue_usage_invoices(): void
    {
        [$user, $seller] = $this->rootUserWithSellerTeam();
        $client = Team::factory()->create([
            'name' => 'Respuestos AV',
            'personal_team' => false,
        ]);
        $stripeId = 'in_archived_draft';

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 41668,
            'currency' => 'USD',
            'stripe_invoice_id' => $stripeId,
            'issued_at' => now()->subDays(20),
            'period_from' => now()->subMonths(3),
            'period_to' => now()->subMonths(2),
        ]);

        InvoiceSync::query()->create([
            'team_id' => $seller->id,
            'provider' => 'stripe',
            'external_id' => $stripeId,
            'status' => 'draft',
            'paid' => false,
        ]);

        $invoice = $this->createSellerInvoice($seller, $stripeId, 9, 'STR-OYFPLLPF');
        $invoice->delete();

        app(UsageBillingDashboard::class)->capture();

        $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.overdue_count', 0)
            ->assertJsonPath('widgets.drafts.draft_count', 0)
            ->assertJsonPath('widgets.drafts.open_count', 0);

        $this->assertSame(TeamUsageInvoice::STATUS_VOID, $usage->fresh()->status);
    }

    public function test_finalized_open_invoice_stays_overdue_when_older_than_seven_days(): void
    {
        [$user, $seller] = $this->rootUserWithSellerTeam();
        $client = Team::factory()->create([
            'name' => 'Cliente Vencido',
            'personal_team' => false,
        ]);
        $stripeId = 'in_finalized_open';

        TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 4200,
            'currency' => 'EUR',
            'stripe_invoice_id' => $stripeId,
            'issued_at' => now()->subDays(10),
            'period_to' => now()->subDays(10),
        ]);

        InvoiceSync::query()->create([
            'team_id' => $seller->id,
            'provider' => 'stripe',
            'external_id' => $stripeId,
            'status' => 'open',
            'paid' => false,
            'number' => '0005-1299',
        ]);

        $this->createSellerInvoice($seller, $stripeId, 1, '0005-1299');

        app(UsageBillingDashboard::class)->capture();

        $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.overdue_count', 1)
            ->assertJsonPath('widgets.drafts.draft_count', 0)
            ->assertJsonPath('widgets.drafts.open_count', 1);
    }

    public function test_paid_usage_invoice_leaves_overdue_and_appears_in_last_month_collections(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 27)->startOfDay());
        [$user, $seller] = $this->rootUserWithSellerTeam();
        $client = Team::factory()->create([
            'name' => 'Respuestos AV',
            'personal_team' => false,
        ]);
        $stripeId = 'in_paid_open_usage';
        $paidAt = now('Europe/Madrid')->startOfMonth()->subDays(2);

        $usage = TeamUsageInvoice::factory()->create([
            'team_id' => $client->id,
            'status' => TeamUsageInvoice::STATUS_OPEN,
            'billed_cents' => 8764,
            'currency' => 'USD',
            'stripe_invoice_id' => $stripeId,
            'issued_at' => now()->subDays(33),
            'period_from' => now()->parse('2026-10-24'),
            'period_to' => now()->parse('2026-11-24'),
        ]);

        InvoiceSync::query()->create([
            'team_id' => $seller->id,
            'provider' => 'stripe',
            'external_id' => $stripeId,
            'status' => 'paid',
            'paid' => true,
            'number' => '0005-1299',
            'raw_payload' => ['status_transitions' => ['paid_at' => $paidAt->timestamp]],
        ]);

        $invoice = $this->createSellerInvoice($seller, $stripeId, 2, '0005-1299');
        $invoice->forceFill(['balance' => 0])->save();

        app(UsageBillingDashboard::class)->capture();

        $response = $this->withToken($user->createToken('dashboard')->plainTextToken)
            ->getJson('/api/dashboard?scope=crm')
            ->assertOk()
            ->assertJsonPath('widgets.drafts.overdue_count', 0)
            ->assertJsonPath('widgets.drafts.open_count', 0)
            ->assertJsonPath('widgets.drafts.paid_count', 1);

        $paid = collect($response->json('widgets.drafts.paid_items'));

        $this->assertTrue($paid->contains(fn (array $item): bool => $item['team_name'] === 'Respuestos AV' && $item['amount'] === '87,64 USD' && $item['status'] === 'Cobrada'));
        $this->assertSame(TeamUsageInvoice::STATUS_PAID, $usage->fresh()->status);
    }

    /**
     * @return array{0: User, 1: Team}
     */
    private function rootUserWithSellerTeam(): array
    {
        Role::firstOrCreate(['name' => 'root', 'guard_name' => 'web']);

        $user = User::factory()->withPersonalTeam()->create();
        $team = $user->ownedTeams()->first();
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('root');

        return [$user, $team];
    }

    private function createSellerInvoice(Team $seller, string $stripeId, int $status, string $number): Invoice
    {
        $enterprise = Enterprise::withoutGlobalScopes()->create([
            'team_id' => $seller->id,
            'name' => 'Cliente de consumo',
            'type_id' => 1,
            'status_id' => 1,
        ]);

        return Invoice::withoutGlobalScopes()->create([
            'team_id' => $seller->id,
            'enterprise_id' => $enterprise->id,
            'currency_id' => 978,
            'type_id' => 1,
            'operation' => 'sell',
            'number' => $number,
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'gross_amount' => 100,
            'discount' => 0,
            'total_amount' => 100,
            'balance' => 100,
            'status' => $status,
            'source_provider' => 'stripe',
            'source_reference_id' => $stripeId,
        ]);
    }
}
