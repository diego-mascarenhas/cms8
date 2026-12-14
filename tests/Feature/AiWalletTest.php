<?php

namespace Tests\Feature;

use App\Enums\MeetingTranscriptStatus;
use App\Enums\PaidAdUsageKind;
use App\Models\MeetingTranscript;
use App\Models\PaidAdUsageLog;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\AiWallet;
use App\Services\OpenRouterModelCatalog;
use App\Services\TeamBillingUsageSummaryService;
use App\Services\TokenUsageLogService;
use App\Services\VoiceRecognitionUsageRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AiWalletTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private AiWallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.growhit_credits.monthly_free' => 0]);
        $this->team = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
        $this->wallet = app(AiWallet::class);
    }

    public function test_postpaid_credits_only_cover_new_usage_and_switching_preserves_prior_debt(): void
    {
        $id = $this->team->id;
        $this->assertSame('postpaid', $this->wallet->summary($id)['mode']);
        $this->wallet->assertCanSpend($id);
        PaidAdUsageLog::record($id, PaidAdUsageKind::Video, 1);
        $this->wallet->purchase($id, 100, 'cs_test_original');
        $this->wallet->purchase($id, 100, 'cs_test_original');
        PaidAdUsageLog::record($id, PaidAdUsageKind::Video, 1);
        $this->assertEquals(0, $this->wallet->summary($id)['balance']);
        $this->wallet->configure($id, 'prepaid', 250, 1, 'switch');
        PaidAdUsageLog::record($id, PaidAdUsageKind::Video, 1);
        $this->assertEquals(61, $this->wallet->summary($id)['balance']);
        $usage = app(TeamBillingUsageSummaryService::class)->currentMonth($this->team);
        $this->assertSame(278, $usage['video_billed_cents']);
        $this->assertSame(278, $usage['billed_cents']);
    }

    public function test_demo_is_spent_first_and_replays_never_charge_twice(): void
    {
        $id = $this->team->id;
        $other = User::factory()->withPersonalTeam()->create()->ownedTeams()->firstOrFail();
        $this->wallet->purchase($id, 500, 'cs_test_buy');
        $this->wallet->configure($id, 'prepaid', 90, 1, 'grant');
        $this->wallet->configure($id, 'prepaid', 90, 1, 'grant');
        PaidAdUsageLog::record($id, PaidAdUsageKind::Voice, 1000);
        $this->assertEquals(10, $this->wallet->summary($id)['bonus']);
        $this->assertEquals(500, $this->wallet->summary($id)['paid']);
        PaidAdUsageLog::record($id, PaidAdUsageKind::Video, 1);
        $this->wallet->record(PaidAdUsageLog::query()->latest('id')->firstOrFail());
        $this->assertEquals(0, $this->wallet->summary($id)['bonus']);
        $this->assertEquals(321, $this->wallet->summary($id)['paid']);
        $this->assertEquals(0, $this->wallet->summary($other->id)['balance']);
        $this->assertSame(0, app(TeamBillingUsageSummaryService::class)->currentMonth($this->team)['billed_cents']);
        $this->assertDatabaseCount('token_wallet_entries', 4);
    }

    public function test_prepaid_checks_known_cost_and_blocks_without_balance(): void
    {
        $id = $this->team->id;
        $this->wallet->configure($id, 'prepaid', 189, 1, 'grant');
        try
        {
            $this->wallet->assertVideo($id, ['scenes' => [['spoken' => 'La voz también se cobra.']]]);
            $this->fail('The video requires more than the available credits.');
        } catch (HttpException $exception)
        {
            $this->assertSame(402, $exception->getStatusCode());
        }
        PaidAdUsageLog::record($id, PaidAdUsageKind::Video, 1);
        $this->expectException(HttpException::class);
        $this->wallet->assertCanSpend($id);
    }

    public function test_metered_tokens_and_audio_are_not_invoiced_again(): void
    {
        $id = $this->team->id;
        $this->mock(OpenRouterModelCatalog::class)->shouldReceive('find')->andReturn([
            'prompt_per_million' => 1.0, 'completion_per_million' => 5.0,
        ]);
        $this->wallet->configure($id, 'prepaid', 500, 1, 'grant');
        TokenUsageLogService::log($id, 'Assistant', 10000, promptTokens: 5000, completionTokens: 5000);
        $this->assertEquals(470, $this->wallet->summary($id)['balance']);
        $meeting = MeetingTranscript::withoutGlobalScopes()->create([
            'team_id' => $id, 'title' => 'Reunión', 'original_filename' => 'audio.mp3',
            'audio_path' => 'meetings/audio.mp3', 'status' => MeetingTranscriptStatus::Ready,
            'turns' => [['end_seconds' => 60]],
        ]);
        $meeting->update(['title' => 'Updated title']);
        $recorder = app(VoiceRecognitionUsageRecorder::class);
        $recorder->record($id, 60, externalRef: 'sample');
        $recorder->record($id, 60, externalRef: 'sample');
        $this->assertEqualsWithDelta(462.6, $this->wallet->summary($id)['balance'], 0.00001);
        $recorder->record($id, 30, externalRef: 'sample');
        $this->assertEqualsWithDelta(464.45, $this->wallet->summary($id)['balance'], 0.00001);
        $summary = app(TeamBillingUsageSummaryService::class);
        $usage = $summary->currentMonth($this->team);
        $this->assertSame(0, $usage['billed_cents']);
        $this->assertSame([], $summary->billableLines($usage, 'Test'));
    }

    public function test_fractional_usage_exhausts_bonus_without_negative_balance_or_postpaid_debt(): void
    {
        $id = $this->team->id;
        $this->wallet->configure($id, 'prepaid', 1, 1, 'grant');
        PaidAdUsageLog::record($id, PaidAdUsageKind::Voice, 1);
        $this->assertEquals(0.92, $this->wallet->summary($id)['balance']);
        $this->wallet->assertCanSpend($id);
        PaidAdUsageLog::record($id, PaidAdUsageKind::Voice, 100);
        $this->assertEquals(0, $this->wallet->summary($id)['balance']);
        $this->assertSame(0, app(TeamBillingUsageSummaryService::class)->currentMonth($this->team)['billed_cents']);
    }

    public function test_failed_settlement_rolls_back_the_billable_source(): void
    {
        $this->mock(AiWallet::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Settlement failure'));
        try
        {
            PaidAdUsageLog::record($this->team->id, PaidAdUsageKind::Video, 1);
            $this->fail('The usage and wallet entry must be atomic.');
        } catch (\RuntimeException $exception)
        {
            $this->assertSame('Settlement failure', $exception->getMessage());
        }
        $this->assertSame(0, PaidAdUsageLog::query()->count());
    }

    public function test_monthly_free_floor_tops_up_bonus_once_per_month(): void
    {
        $id = $this->team->id;
        $this->wallet->configure($id, 'prepaid', 0, 1, 'floor', 200);
        $this->assertEquals(200, $this->wallet->summary($id)['bonus']);
        $this->assertEquals(200, $this->wallet->summary($id)['monthly_free']);
        PaidAdUsageLog::record($id, PaidAdUsageKind::Voice, 1000);
        $this->assertEquals(120, $this->wallet->summary($id)['bonus']);
        $this->wallet->ensureMonthlyFree($id);
        $this->assertEquals(120, $this->wallet->summary($id)['bonus']);
        $this->travel(1)->month();
        $this->assertSame(1, $this->wallet->grantDueMonthlyFree());
        $this->assertEquals(200, $this->wallet->summary($id)['bonus']);
        $this->assertSame(0, $this->wallet->grantDueMonthlyFree());
    }

    public function test_monthly_free_does_not_reduce_bonus_above_the_floor(): void
    {
        $id = $this->team->id;
        $this->wallet->configure($id, 'postpaid', 300, 1, 'above', 100);
        $this->assertEquals(300, $this->wallet->summary($id)['bonus']);
        $this->wallet->ensureMonthlyFree($id);
        $this->assertEquals(300, $this->wallet->summary($id)['bonus']);
    }

    public function test_global_monthly_free_always_tops_up_even_without_team_override(): void
    {
        config(['services.stripe.growhit_credits.monthly_free' => 500]);
        $id = $this->team->id;
        $this->assertEquals(500, $this->wallet->summary($id)['bonus']);
        $this->assertEquals(500, $this->wallet->summary($id)['monthly_free']);
        PaidAdUsageLog::record($id, PaidAdUsageKind::Voice, 1000);
        $this->assertEquals(420, $this->wallet->summary($id)['bonus']);
        $this->wallet->configure($id, 'postpaid', 0, 1, 'raise', 800);
        $this->assertEquals(800, $this->wallet->summary($id)['bonus']);
        $this->assertEquals(800, $this->wallet->summary($id)['monthly_free']);
    }
}
