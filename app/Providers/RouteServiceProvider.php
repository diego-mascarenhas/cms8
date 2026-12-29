<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request)
        {
            if ($request->is('api/wordpress/webhook/*') || $request->is('api/chat/*') || $request->is('api/import/*'))
            {
                return Limit::none();
            }

            $bucket = $request->routeIs('api.growhit-game.meeting-reports.recording-chunk')
                ? 'meeting-chunk:'.$request->ip() : $request->ip();

            return Limit::perMinute((int) config('app.api_rate_limit_per_minute'))->by($bucket);
        });

        RateLimiter::for('auth-register', function (Request $request)
        {
            return Limit::perMinute(6)->by((string) $request->ip());
        });

        RateLimiter::for('import', function (Request $request)
        {
            $token = (string) $request->bearerToken();
            $bucket = $token !== '' ? hash('sha256', $token) : (string) $request->ip();

            return Limit::perMinute((int) config('import.rate_limit_per_minute', 120))->by($bucket);
        });

        RateLimiter::for('growhit-live-meeting', function (Request $request): Limit
        {
            $player = $request->user('sanctum')?->getAuthIdentifier() ?? $request->ip();
            $limit = $request->routeIs('api.growhit-game.meetings.live-turn') ? 60 : 12;

            return Limit::perMinute($limit)->by($request->route()->getName().':'.$player);
        });

        RateLimiter::for('payment-link-checkout', function (Request $request)
        {
            $perMinute = in_array(config('app.env'), ['local', 'testing'], true) ? 500 : 20;

            return Limit::perMinute($perMinute)->by($request->ip());
        });

        $this->routes(function ()
        {
            Route::middleware('api')
                ->prefix('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));

            // Stripe webhook - NO middleware to avoid CSRF (default account)
            Route::post('/stripe/webhook', [\App\Http\Controllers\StripeWebhookController::class, 'handleWebhook']);
            // Per-category Stripe webhooks (multi-account)
            Route::post('/stripe/webhook/{category}', [\App\Http\Controllers\CategoryStripeWebhookController::class, 'handleWebhook'])
                ->where('category', 'mentoring|mailer|prospecting|hosting|support');

            // Local WhatsApp (Baileys) webhook - NO web middleware to avoid CSRF
            Route::post('/webhook/whatsapp-local', [\App\Http\Controllers\WhatsAppLocalWebhookController::class, 'handleIncomingMessage'])
                ->name('webhook.whatsapp-local');
            Route::post('/webhook/whatsapp-local/{hash}', [\App\Http\Controllers\WhatsAppLocalWebhookController::class, 'handleIncomingMessage'])
                ->name('webhook.whatsapp-local.team');
            // Callback from Node when WhatsApp session connects: link number to team (token in body, no CSRF)
            Route::post('/chat/whatsapp-linked', [\App\Http\Controllers\ChatController::class, 'whatsappLinked'])
                ->name('chat.whatsapp-linked');

            // Mailbox package removed - routes commented out
            // Route::middleware('mailbox')
            // 	->prefix('mailbox')
            // 	->group(base_path('routes/mailbox.php'));
        });
    }
}
