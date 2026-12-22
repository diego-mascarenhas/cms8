<?php

namespace Tests\Feature;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\PaymentAccount;
use App\Models\Team;
use App\Models\User;
use App\Services\Finance\BankStatementAssignmentSuggestionService;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BankStatementAssignmentSuggestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([CurrencySeeder::class]);
    }

    public function test_stripe_payout_line_suggests_a_transfer_from_the_stripe_account(): void
    {
        [$user, $bank, $statement, $line, $stripe] = $this->seedStripePayoutLine();

        $suggestion = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line,
            (int) $user->current_team_id,
            '',
            (int) $bank->id,
        );

        $this->assertSame('transfer', $suggestion['suggested_kind']);
        $this->assertSame((int) $stripe->id, $suggestion['suggested_transfer_account_id']);
        $this->assertNull($suggestion['suggested_invoice_id']);
        $this->assertStringContainsString('Stripe', (string) $suggestion['suggestion_reason']);

        $this->actingAs($user)
            ->get(route('payment-account.statements.reconcile', [$bank, $statement]))
            ->assertOk()
            ->assertSee('Stripe', false)
            ->assertSee(__('Retiro de :processor hacia esta cuenta.', ['processor' => 'Stripe']), false);
    }

    public function test_client_transfer_is_not_treated_as_a_stripe_payout(): void
    {
        [$user, $bank, $statement, $line] = $this->seedStripePayoutLine();
        unset($statement);

        $line->forceFill([
            'reference' => 'trf. catapulta editores s.l.',
            'description' => 'trf. catapulta editores s.l.',
        ])->save();

        $suggestion = app(BankStatementAssignmentSuggestionService::class)->candidatesForLine(
            $line->fresh(),
            (int) $user->current_team_id,
            '',
            (int) $bank->id,
        );

        $this->assertNotSame('transfer', $suggestion['suggested_kind']);
        $this->assertNull($suggestion['suggested_transfer_account_id']);
    }

    /**
     * @return array{0: User, 1: PaymentAccount, 2: BankStatement, 3: BankStatementLine, 4: PaymentAccount}
     */
    private function seedStripePayoutLine(): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');
        $user = $user->fresh();

        $bank = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'RURALVIA',
            'name' => 'Caja Rural',
            'currency_id' => 978,
            'status' => 1,
        ]);
        $stripe = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'code' => 'STRIPE',
            'name' => 'Stripe',
            'currency_id' => 978,
            'status' => 1,
        ]);

        $statement = BankStatement::query()->create([
            'team_id' => $team->id,
            'payment_account_id' => $bank->id,
            'provider' => BankStatement::PROVIDER_UPLOAD,
            'period_year' => 2026,
            'period_month' => 9,
            'source' => BankStatement::SOURCE_UPLOAD,
            'original_filename' => 'movimientos.xlsx',
        ]);

        $line = BankStatementLine::query()->create([
            'bank_statement_id' => $statement->id,
            'payment_account_id' => $bank->id,
            'external_id' => '1197',
            'reference' => 'trf. stripe',
            'description' => 'trf. stripe',
            'occurred_at' => '2026-09-29',
            'amount' => 1847.62,
            'currency' => 'EUR',
            'match_status' => 'statement_only',
        ]);

        return [$user, $bank, $statement, $line, $stripe];
    }
}
