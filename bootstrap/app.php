<?php

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\AuthenticateImportCredential;
use App\Http\Middleware\AuthenticateMediaFetch;
use App\Http\Middleware\AuthenticateSanctumOrTeamToken;
use App\Http\Middleware\EnsurePasswordsUnlocked;
use App\Http\Middleware\EnsureRegistrationBillingComplete;
use App\Http\Middleware\LocaleMiddleware;
use App\Http\Middleware\ModifyMenuBasedOnRole;
use App\Http\Middleware\PrepareDemoPresentation;
use App\Http\Middleware\PreventRequestsDuringMaintenance;
use App\Http\Middleware\RecordUserProductPresence;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\TeamTokenAuth;
use App\Http\Middleware\TrackContactViewing;
use App\Http\Middleware\TrimStrings;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\ValidateSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware)
    {
        // Global middleware
        $middleware->use([
            // \App\Http\Middleware\TrustHosts::class,
            TrustProxies::class,
            \Illuminate\Http\Middleware\HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
            TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        ]);

        // Web middleware group
        $middleware->web(append: [
            LocaleMiddleware::class,
            ModifyMenuBasedOnRole::class,
            TrackContactViewing::class,
            EnsureRegistrationBillingComplete::class,
            PrepareDemoPresentation::class,
            \App\Http\Middleware\RestrictDemoVisitor::class,
            RecordUserProductPresence::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\RestrictDemoVisitor::class,
            RecordUserProductPresence::class,
        ]);

        // API middleware group. throttle:api counts requests per client IP.
        // Throttle runs before auth so a rejected token still consumes the IP allowance.
        $middleware->throttleApi();
        $middleware->priority([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ]);
        $middleware->api(prepend: [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        ]);

        // Middleware aliases
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
            'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
            'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
            'can' => \Illuminate\Auth\Middleware\Authorize::class,
            'guest' => RedirectIfAuthenticated::class,
            'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
            'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            'signed' => ValidateSignature::class,
            'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
            'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            'role' => RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'team.token' => TeamTokenAuth::class,
            'auth.api' => AuthenticateSanctumOrTeamToken::class,
            'import.credential' => AuthenticateImportCredential::class,
            'auth.media' => AuthenticateMediaFetch::class,
            'passwords.unlocked' => EnsurePasswordsUnlocked::class,
        ]);

        // Encrypt cookies
        $middleware->encryptCookies(except: [
            // Add any cookies that should not be encrypted
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions)
    {
        $exceptions->dontFlash(['sentry.sentry_api_token']);

        $redirectNotAuthorized = function (?string $message = null)
        {
            $redirect = redirect('/misc-not-authorized');
            $message = is_string($message) ? trim($message) : '';

            if ($message !== '' && ! in_array(strtolower($message), ['forbidden', 'unauthorized', 'this action is unauthorized.'], true))
            {
                $redirect->with('unauthorized_message', $message);
            }

            return $redirect;
        };

        // Livewire swaps the `redirect` binding for its own Redirector, which returns itself instead
        // of a RedirectResponse so it can drive the redirect from the component lifecycle. Handing
        // that object back to the router blows up with a TypeError, so let Livewire keep the 403 and
        // render its own error state, the same exemption the middleware already makes for it.
        $wantsPlainForbidden = function ($request): bool
        {
            return $request->expectsJson()
                || $request->hasHeader('X-Livewire')
                || str_starts_with($request->path(), 'livewire');
        };

        $exceptions->render(function (HttpException $e, $request) use ($redirectNotAuthorized, $wantsPlainForbidden)
        {
            if ($e->getStatusCode() !== 403 || $wantsPlainForbidden($request))
            {
                return null;
            }

            return $redirectNotAuthorized($e->getMessage());
        });

        $exceptions->render(function (AuthorizationException $e, $request) use ($redirectNotAuthorized, $wantsPlainForbidden)
        {
            if ($wantsPlainForbidden($request))
            {
                return null;
            }

            return $redirectNotAuthorized($e->getMessage());
        });
    })->create();
