<?php

namespace App\Http\Middleware;

use App\Support\MediaFetchSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMediaFetch
{
    public function handle(Request $request, Closure $next): Response
    {
        if (MediaFetchSignature::matches($request))
        {
            $request->attributes->set('media_fetch', true);

            return $next($request);
        }

        return app(AuthenticateSanctumOrTeamToken::class)->handle($request, $next);
    }
}
