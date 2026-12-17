<?php

namespace App\Services\Billing;

use App\Enums\PaidAdUsageKind;
use App\Enums\TeamBillingProduct;
use App\Models\ExchangeRate;
use App\Models\MeetingTranscript;
use App\Models\PaidAdUsageLog;
use App\Models\Team;
use App\Models\TeamBillingRate;
use App\Models\TokenUsageLog;
use App\Models\VoiceRecognitionUsageLog;
use App\Services\TeamApiUsageStatsService;
use App\Services\TokenBillingRateService;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

class AiWallet
{
    /** Integer microcredits: one credit equals one US cent. */
    private const SCALE = 1000000;

    private function db(): Connection
    {
        return (new Team)->getConnection();
    }

    public function summary(int $teamId): array
    {
        $this->ensureMonthlyFree($teamId);
        $row = $this->db()->table('token_wallets')->where('team_id', $teamId)->first();
        $paid = (int) ($row->paid ?? 0);
        $bonus = (int) ($row->bonus ?? 0);

        return [
            'teamId' => $teamId,
            'mode' => $row->mode ?? 'postpaid',
            'bonus' => $bonus / self::SCALE,
            'paid' => $paid / self::SCALE,
            'balance' => ($bonus + $paid) / self::SCALE,
            'monthly_free' => $this->monthlyFreeFloor((int) ($row->monthly_free ?? 0)),
            'monthly_free_override' => (int) ($row->monthly_free ?? 0),
        ];
    }

    public function assertCanSpend(int $teamId, float $minimum = 0): void
    {
        $wallet = $this->summary($teamId);
        abort_if($wallet['mode'] === 'prepaid' && ($wallet['balance'] <= 0 || $wallet['balance'] < $minimum), 402, 'Saldo de IA insuficiente. Recargá créditos para continuar.');
    }

    public function assertVideo(int $teamId, array $payload): void
    {
        if ($this->summary($teamId)['mode'] !== 'prepaid')
        {
            return;
        }
        $characters = array_sum(array_map(static fn (array $scene): int => mb_strlen($scene['spoken']), $payload['scenes']));
        $video = $this->price($teamId, 'video', 1, now());
        $voice = $this->price($teamId, 'voice', $characters, now());
        $this->assertCanSpend($teamId, ($video + $voice) / self::SCALE);
    }

    public function configure(int $teamId, string $mode, int $bonus, int $actorId, string $reference, int $monthlyFree = 0): void
    {
        if (! in_array($mode, ['prepaid', 'postpaid'], true) || $bonus < 0 || $monthlyFree < 0 || $reference === '')
        {
            throw new InvalidArgumentException('Invalid wallet configuration.');
        }

        $this->db()->transaction(function () use ($teamId, $mode, $bonus, $actorId, $reference, $monthlyFree): void
        {
            Team::query()->lockForUpdate()->findOrFail($teamId);
            $wallet = $this->db()->table('token_wallets')->where('team_id', $teamId)->lockForUpdate()->first();
            if ($this->db()->table('token_wallet_entries')->where('reference', 'admin:'.$reference)->exists())
            {
                return;
            }

            $bonusAdd = $bonus * self::SCALE;
            $currentBonus = (int) ($wallet->bonus ?? 0) + $bonusAdd;
            $floor = $this->monthlyFreeFloor($monthlyFree);
            $floorTopUp = max(0, $floor * self::SCALE - $currentBonus);
            $totalBonus = $bonusAdd + $floorTopUp;

            $this->db()->table('token_wallets')->updateOrInsert(['team_id' => $teamId], [
                'mode' => $mode,
                'bonus' => (int) ($wallet->bonus ?? 0) + $totalBonus,
                'paid' => (int) ($wallet->paid ?? 0),
                'monthly_free' => $monthlyFree,
            ]);
            $this->db()->table('token_wallet_entries')->insert([
                'team_id' => $teamId,
                'reference' => 'admin:'.$reference,
                'mode' => $mode,
                'kind' => 'configuration',
                'actor_id' => $actorId,
                'paid' => 0,
                'bonus' => $totalBonus,
                'created_at' => now(),
            ]);

            if ($floorTopUp > 0 || $floor > 0)
            {
                $this->db()->table('token_wallet_entries')->insertOrIgnore([
                    'team_id' => $teamId,
                    'reference' => $this->monthlyReference($teamId),
                    'mode' => $mode,
                    'kind' => 'monthly',
                    'actor_id' => $actorId,
                    'paid' => 0,
                    'bonus' => $floorTopUp,
                    'created_at' => now(),
                ]);
            }
        }, 3);
    }

    public function purchase(int $teamId, int $credits, string $sessionId): void
    {
        if ($credits <= 0 || $sessionId === '')
        {
            throw new InvalidArgumentException('Invalid purchase.');
        }
        $this->credit($teamId, 'stripe:'.$sessionId, 0, $credits);
    }

    /** Grant bonus (non-purchased) credits once per reference. */
    public function grantBonus(int $teamId, int $credits, string $reference, ?int $actorId = null): void
    {
        if ($credits <= 0 || $reference === '')
        {
            throw new InvalidArgumentException('Invalid bonus grant.');
        }
        $this->credit($teamId, $reference, $credits, 0, null, $actorId);
    }

    public function ensureMonthlyFree(int $teamId): void
    {
        $this->db()->transaction(function () use ($teamId): void
        {
            Team::query()->lockForUpdate()->findOrFail($teamId);
            $wallet = $this->db()->table('token_wallets')->where('team_id', $teamId)->lockForUpdate()->first();
            $teamFloor = (int) ($wallet->monthly_free ?? 0);
            $monthlyFree = $this->monthlyFreeFloor($teamFloor);
            if ($monthlyFree < 1)
            {
                return;
            }

            $reference = $this->monthlyReference($teamId);
            if ($this->db()->table('token_wallet_entries')->where('reference', $reference)->exists())
            {
                return;
            }

            $bonus = (int) ($wallet->bonus ?? 0);
            $need = max(0, $monthlyFree * self::SCALE - $bonus);
            $mode = $wallet->mode ?? 'postpaid';
            $this->db()->table('token_wallets')->updateOrInsert(['team_id' => $teamId], [
                'mode' => $mode,
                'bonus' => $bonus + $need,
                'paid' => (int) ($wallet->paid ?? 0),
                'monthly_free' => $teamFloor,
            ]);
            $this->db()->table('token_wallet_entries')->insert([
                'team_id' => $teamId,
                'reference' => $reference,
                'mode' => $mode,
                'kind' => 'monthly',
                'actor_id' => null,
                'paid' => 0,
                'bonus' => $need,
                'created_at' => now(),
            ]);
        }, 3);
    }

    public function grantDueMonthlyFree(): int
    {
        $granted = 0;
        foreach (Team::query()->pluck('id') as $teamId)
        {
            $before = $this->db()->table('token_wallet_entries')->where('reference', $this->monthlyReference((int) $teamId))->exists();
            $this->ensureMonthlyFree((int) $teamId);
            if (! $before && $this->db()->table('token_wallet_entries')->where('reference', $this->monthlyReference((int) $teamId))->exists())
            {
                $granted++;
            }
        }

        return $granted;
    }

    /** Effective monthly free credits: global floor, optionally raised per team. */
    private function monthlyFreeFloor(int $teamFloor): int
    {
        return max($teamFloor, max(0, (int) config('services.stripe.growhit_credits.monthly_free', 0)));
    }

    private function monthlyReference(int $teamId): string
    {
        return 'monthly:'.$teamId.':'.now()->format('Y-m');
    }

    private function credit(int $teamId, string $reference, int $bonus, int $paid, ?string $mode = null, ?int $actor = null): void
    {
        $this->db()->transaction(function () use ($teamId, $reference, $bonus, $paid, $mode, $actor): void
        {
            Team::query()->lockForUpdate()->findOrFail($teamId);
            $wallet = $this->db()->table('token_wallets')->where('team_id', $teamId)->lockForUpdate()->first();
            if ($this->db()->table('token_wallet_entries')->where('reference', $reference)->exists())
            {
                return;
            }
            $mode ??= $wallet->mode ?? 'postpaid';
            $this->db()->table('token_wallets')->updateOrInsert(['team_id' => $teamId], [
                'mode' => $mode,
                'bonus' => ($wallet->bonus ?? 0) + $bonus * self::SCALE,
                'paid' => ($wallet->paid ?? 0) + $paid * self::SCALE,
                'monthly_free' => (int) ($wallet->monthly_free ?? 0),
            ]);
            $this->db()->table('token_wallet_entries')->insert([
                'team_id' => $teamId, 'reference' => $reference, 'mode' => $mode,
                'kind' => $actor ? 'configuration' : 'purchase', 'actor_id' => $actor,
                'paid' => $paid * self::SCALE, 'bonus' => $bonus * self::SCALE, 'created_at' => now(),
            ]);
        }, 3);
    }

    public function record(TokenUsageLog|MeetingTranscript|VoiceRecognitionUsageLog|PaidAdUsageLog $log, bool $correction = false): void
    {
        $teamId = (int) $log->team_id;
        if (! $teamId || ! $this->db()->table('token_wallets')->where('team_id', $teamId)->exists())
        {
            return;
        }
        $at = $log instanceof VoiceRecognitionUsageLog ? $log->recognized_at : $log->created_at;
        $at ??= now();
        if ($log instanceof TokenUsageLog)
        {
            if (isset($log->billed_usage['wallet_gross_cents']))
            {
                return;
            }
            $kind = 'tokens';
            $billed = TeamApiUsageStatsService::billedUsageForLog($log);
            $model = TeamApiUsageStatsService::modelForLog($log, $billed);
            $usd = app(ClientTokenPresenter::class)->costUsd($billed['prompt_tokens'], $billed['completion_tokens'], $model);
            $amount = (int) round($usd * 100 * self::SCALE);
            $invoice = (int) round($usd * 100 * TokenBillingRateService::usdToDisplay($at)) * self::SCALE;
            $log->billed_usage = array_merge($log->billed_usage ?? [], ['wallet_gross_cents' => (int) ($invoice / self::SCALE)]);
            $log->saveQuietly();
        } else
        {
            [$kind, $quantity] = match (true)
            {
                $log instanceof MeetingTranscript => ['transcription', $log->billedAudioSeconds()],
                $log instanceof VoiceRecognitionUsageLog => ['recognition', $log->seconds],
                default => [$log->kind === PaidAdUsageKind::Voice ? 'voice' : 'video', $log->quantity],
            };
            $amount = $this->price($teamId, $kind, $quantity, $at, $invoice);
        }
        if ($amount <= 0 && ! $correction)
        {
            return;
        }
        $reference = $kind.':'.$log->getKey();
        $actorId = $log instanceof TokenUsageLog ? ($log->billed_usage['actor_id'] ?? null) : null;
        $this->db()->transaction(function () use ($teamId, $reference, $kind, $at, $amount, $invoice, $correction, $actorId): void
        {
            $query = $this->db()->table('token_wallets')->where('team_id', $teamId);
            $wallet = $query->lockForUpdate()->first();
            $entries = $this->db()->table('token_wallet_entries')->where('reference', $reference);
            $prior = $entries->first();
            if (! $wallet || ($prior && ! $correction))
            {
                return;
            }
            if ($prior)
            {
                $wallet->bonus -= $prior->bonus;
                $wallet->paid -= $prior->paid;
                $wallet->mode = $prior->mode;
            }
            $bonus = min($amount, $wallet->bonus);
            $paid = min($amount - $bonus, $wallet->paid);
            $covered = $wallet->mode === 'prepaid' ? $invoice : (int) round($invoice * (($bonus + $paid) / max(1, $amount)));
            $query->update(['bonus' => $wallet->bonus - $bonus, 'paid' => $wallet->paid - $paid]);
            $this->db()->table('token_wallet_entries')->updateOrInsert(['reference' => $reference], [
                'team_id' => $teamId, 'mode' => $wallet->mode, 'kind' => $kind,
                'actor_id' => $prior->actor_id ?? $actorId,
                'bonus' => -$bonus, 'paid' => -$paid, 'covered' => $covered, 'used_at' => $at, 'created_at' => $prior->created_at ?? now(),
            ]);
        }, 3);
    }

    private function price(int $teamId, string $kind, int $quantity, CarbonInterface $at, ?int &$invoice = null): int
    {
        [$product, $unit] = match ($kind)
        {
            'voice' => [TeamBillingProduct::ElevenlabsVoiceThousand, 1000],
            'video' => [TeamBillingProduct::PaidAdVideo, 1],
            default => [TeamBillingProduct::TranscriptionMinute, 60],
        };
        $currency = $this->currency($kind);
        $fx = $currency === 'USD' ? 1 : ExchangeRate::rateOnOrBeforeDate($currency, 'USD', $at);
        if (! $fx)
        {
            throw new RuntimeException('Missing USD exchange rate for '.$currency);
        }

        $invoice = (int) round(TeamBillingRate::amountOn($teamId, $product, $at) * max(0, $quantity) / $unit * 100 * self::SCALE);

        return (int) round($invoice * $fx);
    }

    private function currency(string $kind): string
    {
        $key = match ($kind)
        {
            'voice' => 'elevenlabs_voice_billing',
            'video' => 'paid_ad_video_billing',
            'tokens' => 'token_billing',
            default => 'transcription_billing',
        };

        return strtoupper(config("humano_pricing.{$key}.currency", 'USD'));
    }

    public function covered(int $teamId, CarbonInterface $from, CarbonInterface $to, CarbonInterface $asOf): array
    {
        $totals = $this->db()->table('token_wallet_entries')->where('team_id', $teamId)
            ->whereBetween('used_at', [$from, $to])->selectRaw('kind, sum(covered) as total')->groupBy('kind')->pluck('total', 'kind');
        $result = [];
        foreach ($totals as $kind => $amount)
        {
            $result[$kind] = TokenBillingRateService::toDisplayCents((int) round($amount / self::SCALE), $this->currency($kind), $asOf);
        }

        return $result;
    }
}
