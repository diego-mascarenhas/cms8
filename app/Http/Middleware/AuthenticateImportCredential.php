<?php

namespace App\Http\Middleware;

use App\Enums\InvoiceSourceProvider;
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
        $plainToken = $request->bearerToken();
        $credential = $this->credentials->findActiveByPlainToken($plainToken);

        if ($credential instanceof ImportCredential)
        {
            $team = $credential->team;
            if (! $team instanceof Team)
            {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $this->credentials->touch($credential);
            $this->authorizeImport($request, $team, (string) $credential->source_provider, $credential);

            return $next($request);
        }

        $team = Team::findByPlainApiToken($plainToken);
        if (! $team instanceof Team)
        {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $sourceProvider = (string) config('import.source_provider', InvoiceSourceProvider::IdoneoImport->value);
        $this->authorizeImport($request, $team, $sourceProvider);

        return $next($request);
    }

    private function authorizeImport(Request $request, Team $team, string $sourceProvider, ?ImportCredential $credential = null): void
    {
        if ($credential instanceof ImportCredential)
        {
            $request->attributes->set('import_credential', $credential);
        }

        $request->attributes->set('team', $team);
        $request->attributes->set('team_id', $team->id);
        $request->attributes->set('source_provider', $sourceProvider);
        $request->merge(['team_id' => $team->id]);
    }
}
