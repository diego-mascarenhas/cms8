<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitCreditRequest;
use App\Services\Billing\AiWallet;
use App\Services\Billing\GrowhitAiCreditCheckout;
use Illuminate\Http\JsonResponse;
use Stripe\Exception\ApiErrorException;
use Stripe\Service\Checkout\SessionService;
use Stripe\StripeClient;

class GrowhitCreditController extends Controller
{
    public function show(GrowhitCreditRequest $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(app(AiWallet::class)->summary($request->integer('teamId')) + [
            'canPurchase' => $user->canManageTeam($user->currentTeam)
                && filled(config('services.stripe.secret'))
                && filled(config('cashier.webhook.secret')),
            'packs' => GrowhitAiCreditCheckout::catalog(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function checkout(GrowhitCreditRequest $request): JsonResponse
    {
        abort_unless(config('cashier.webhook.secret'), 503);
        $game = $request->string('frontend_url')->toString();
        $sessions = app(SessionService::class, ['client' => new StripeClient($this->stripeKey())]);
        $credits = $request->integer('credits');
        $cents = GrowhitAiCreditCheckout::cents($credits);
        abort_unless($cents !== null, 422);

        try
        {
            $session = $sessions->create([
                'mode' => 'payment',
                'ui_mode' => 'hosted',
                'adaptive_pricing' => ['enabled' => false],
                'success_url' => $game.'?credits=success',
                'cancel_url' => $game.'?credits=cancelled',
                'metadata' => [
                    'purpose' => GrowhitAiCreditCheckout::PURPOSE,
                    'team_id' => (string) $request->integer('teamId'),
                    'user_id' => (string) $request->user()->id,
                    'credits' => (string) $credits,
                ],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $cents,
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

    private function stripeKey(): string
    {
        $key = (string) config('services.stripe.secret');
        abort_unless(preg_match('/^[sr]k_(live|test)_\S+$/', $key), 503);

        return $key;
    }
}
