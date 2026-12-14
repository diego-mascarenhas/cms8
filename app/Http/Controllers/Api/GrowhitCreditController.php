<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitCreditRequest;
use App\Services\Billing\AiWallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Service\Checkout\SessionService;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;

class GrowhitCreditController extends Controller
{
    private const PURPOSE = 'growhit_ai_credits';

    public function show(GrowhitCreditRequest $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(app(AiWallet::class)->summary($request->integer('teamId')) + [
            'canPurchase' => $user->canManageTeam($user->currentTeam)
                && filled(config('services.stripe.secret'))
                && filled(config('services.stripe.growhit_credits.game_url'))
                && filled(config('services.stripe.growhit_credits.webhook_secret')),
            'packs' => config('services.stripe.growhit_credits.packs'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function checkout(GrowhitCreditRequest $request): JsonResponse
    {
        $game = config('services.stripe.growhit_credits.game_url');
        abort_unless($game && config('services.stripe.growhit_credits.webhook_secret'), 503);
        $sessions = app(SessionService::class, ['client' => new StripeClient($this->stripeKey())]);
        $credits = $request->integer('credits');

        try
        {
            $session = $sessions->create([
                'mode' => 'payment',
                'ui_mode' => 'hosted',
                'adaptive_pricing' => ['enabled' => false],
                'success_url' => $game.'?credits=success',
                'cancel_url' => $game.'?credits=cancelled',
                'metadata' => [
                    'purpose' => self::PURPOSE,
                    'team_id' => (string) $request->integer('teamId'),
                    'user_id' => (string) $request->user()->id,
                    'credits' => (string) $credits,
                ],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $credits,
                        'product_data' => ['name' => "Growhit · {$credits} AI credits"],
                    ],
                ]],
            ]);
        } catch (ApiErrorException $exception)
        {
            report($exception);
            abort(502, __('Checkout is unavailable.'));
        }
        abort_unless($session->url, 502);

        return response()->json(['url' => $session->url]);
    }

    public function webhook(Request $request): Response
    {
        $secret = config('services.stripe.growhit_credits.webhook_secret');
        abort_unless($secret, 503);
        try
        {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|UnexpectedValueException)
        {
            abort(400);
        }

        $live = substr($this->stripeKey(), 3, 5) === 'live_';
        $session = $event->data->object;
        if (! in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
            || $event->livemode !== $live || $session->livemode !== $live
            || $session->object !== 'checkout.session' || $session->mode !== 'payment'
            || $session->payment_status !== 'paid' || $session->currency !== 'usd'
            || ($session->metadata->purpose ?? null) !== self::PURPOSE)
        {
            return response()->noContent();
        }

        $metadata = $session->metadata;
        $credits = $session->amount_total;
        abort_unless(in_array($credits, config('services.stripe.growhit_credits.packs'), true)
            && $metadata->credits === (string) $credits
            && $this->validId($metadata->team_id) && $this->validId($metadata->user_id)
            && is_string($session->id) && str_starts_with($session->id, $live ? 'cs_live_' : 'cs_test_'), 400);

        app(AiWallet::class)->purchase((int) $metadata->team_id, $credits, $session->id);

        return response()->noContent();
    }

    private function validId(mixed $id): bool
    {
        return (int) $id > 0 && (string) (int) $id === $id;
    }

    private function stripeKey(): string
    {
        $key = (string) config('services.stripe.secret');
        abort_unless(preg_match('/^[sr]k_(live|test)_\S+$/', $key), 503);

        return $key;
    }
}
