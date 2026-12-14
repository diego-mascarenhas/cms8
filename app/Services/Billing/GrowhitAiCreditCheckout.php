<?php

namespace App\Services\Billing;

class GrowhitAiCreditCheckout
{
    public const PURPOSE = 'growhit_ai_credits';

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

        $credits = $session['amount_total'] ?? null;
        $sessionId = $session['id'] ?? null;
        abort_unless(in_array($credits, config('services.stripe.growhit_credits.packs'), true)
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
