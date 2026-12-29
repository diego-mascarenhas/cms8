<?php

namespace App\Http\Middleware;

use App\Models\ImportCredential;
use App\Models\Team;
use App\Services\Import\ImportCredentialService;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateImportCredential implements AuthenticatesRequests
{
    public function __construct(
        private readonly ImportCredentialService $credentials,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $credential = $this->credentials->findActiveByPlainToken($request->bearerToken());

        if (! $credential instanceof ImportCredential)
        {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $team = $credential->team;
        if (! $team instanceof Team)
        {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $this->credentials->touch($credential);

        $request->attributes->set('import_credential', $credential);
        $request->attributes->set('team', $team);
        $request->attributes->set('team_id', $team->id);
        $request->attributes->set('source_provider', $credential->source_provider);
        $request->merge(['team_id' => $team->id]);

        return $next($request);
    }
}
