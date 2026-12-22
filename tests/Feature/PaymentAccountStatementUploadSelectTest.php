<?php

namespace Tests\Feature;

use App\Models\BankStatement;
use App\Models\PaymentAccount;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\PaymentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentAccountStatementUploadSelectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->seed([
            CurrencySeeder::class,
            PaymentTypeSeeder::class,
        ]);
    }

    public function test_upload_statement_modal_uses_styled_year_and_period_selectors(): void
    {
        $user = $this->makeAdminUser();
        $account = PaymentAccount::withoutGlobalScopes()->create([
            'team_id' => (int) $user->current_team_id,
            'code' => 'CAJA',
            'name' => 'Caja Rural',
            'currency_id' => 978,
            'status' => 1,
        ]);

        $page = $this->actingAs($user)
            ->get(route('payment-account.show', $account))
            ->assertOk()
            ->assertSee('id="uploadStatementModal"', false)
            ->assertDontSee('id="period_year" class="form-select"', false)
            ->assertDontSee('id="period" class="form-select"', false);

        $this->assertStyledPeriodSelectors($page->getContent(), (int) now()->year, 'm:'.now()->month);
        $this->assertSame(1, substr_count($page->getContent(), 'assets/vendor/libs/select2/select2.js'));

        $statement = BankStatement::query()->create([
            'team_id' => (int) $user->current_team_id,
            'payment_account_id' => $account->id,
            'provider' => BankStatement::PROVIDER_UPLOAD,
            'period_year' => 2026,
            'period_month' => 11,
            'source' => BankStatement::SOURCE_UPLOAD,
            'original_filename' => 'movimientos_2026-11.xlsx',
            'storage_path' => 'bank-statements/movimientos_2026-11.xlsx',
            'disk' => 'originals',
        ]);

        $reconcile = $this->actingAs($user)
            ->get(route('payment-account.statements.reconcile', [$account, $statement]))
            ->assertOk();

        $this->assertStyledPeriodSelectors($reconcile->getContent(), 2026, 'm:11');
    }

    private function assertStyledPeriodSelectors(string $html, int $year, string $period): void
    {
        $document = new \DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);

        $yearSelect = '//select[@id="period_year" and contains(@class, "select2") and @name="period_year"]';
        $periodSelect = '//select[@id="period" and contains(@class, "select2") and @name="period"]';

        $this->assertCount(1, $xpath->query($yearSelect));
        $this->assertCount(1, $xpath->query($periodSelect));
        $this->assertCount(3, $xpath->query($yearSelect.'/option'));
        $this->assertCount(16, $xpath->query($periodSelect.'/option'));
        $this->assertSame((string) $year, $xpath->evaluate('string('.$yearSelect.'/option[@selected]/@value)'));
        $this->assertSame($period, $xpath->evaluate('string('.$periodSelect.'/option[@selected]/@value)'));
        $this->assertSame('Q1', $xpath->evaluate('normalize-space('.$periodSelect.'/option[@value="q:1"])'));
        $this->assertStringContainsString("$('#period_year')", $html);
        $this->assertStringContainsString("$('#period')", $html);
        $this->assertStringContainsString('allowClear: false', $html);
    }

    private function makeAdminUser(): User
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['user_id' => $user->id]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->assignRole('admin');

        return $user->fresh();
    }
}
