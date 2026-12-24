<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\UserProductPresenceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordUserProductPresence
{
    public function __construct(
        private UserProductPresenceService $presence,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user instanceof User)
        {
            $this->presence->touch($user, $request);
        }

        return $response;
    }
}
