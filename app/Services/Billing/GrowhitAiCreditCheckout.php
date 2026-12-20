<?php

namespace App\Services\Billing;

class GrowhitAiCreditCheckout
{
    public const PURPOSE = 'growhit_ai_credits';

    /**
     * @return array<int, int>
     */
    public static function packs(): array
    {
        $packs = [];
        foreach (config('services.stripe.growhit_credits.packs', []) as $credits => $cents)
        {
            $packs[(int) $credits] = (int) $cents;
        }

        return $packs;
    }

    public static function cents(int $credits): ?int
    {
        return self::packs()[$credits] ?? null;
    }

    /**
     * @return list<array{credits: int, usd: float}>
     */
    public static function catalog(): array
    {
        $catalog = [];
        foreach (self::packs() as $credits => $cents)
        {
            $catalog[] = [
                'credits' => $credits,
                'usd' => $cents / 100,
            ];
        }

        return $catalog;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload): void
    {
        $session = $payload['data']['object'] ?? null;
        if (! is_array($session))
        {
            return;
        }

        $live = str_starts_with((string) config('services.stripe.secret'), 'sk_live_')
            || str_starts_with((string) config('services.stripe.secret'), 'rk_live_');
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];

        if (($payload['livemode'] ?? null) !== $live
            || ($session['livemode'] ?? null) !== $live
            || ($session['object'] ?? null) !== 'checkout.session'
            || ($session['mode'] ?? null) !== 'payment'
            || ($session['payment_status'] ?? null) !== 'paid'
            || ($session['currency'] ?? null) !== 'usd'
            || ($metadata['purpose'] ?? null) !== self::PURPOSE)
        {
            return;
        }

        $credits = (int) ($metadata['credits'] ?? 0);
        $cents = self::cents($credits);
        $sessionId = $session['id'] ?? null;
        abort_unless($cents !== null
            && (int) ($session['amount_total'] ?? 0) === $cents
            && ($metadata['credits'] ?? null) === (string) $credits
            && $this->validId($metadata['team_id'] ?? null)
            && $this->validId($metadata['user_id'] ?? null)
            && is_string($sessionId)
            && str_starts_with($sessionId, $live ? 'cs_live_' : 'cs_test_'), 400);

        app(AiWallet::class)->purchase((int) $metadata['team_id'], $credits, $sessionId);
    }

    private function validId(mixed $id): bool
    {
        return (int) $id > 0 && (string) (int) $id === (string) $id;
    }
}
