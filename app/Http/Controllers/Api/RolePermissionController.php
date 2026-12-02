<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuthorizationMatrixService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RolePermissionController extends Controller
{
    /**
     * Live authorization matrix for the authenticated user's current team.
     * Replaces the old unauthenticated Spatie role dump.
     */
    public function index(Request $request, AuthorizationMatrixService $matrix): JsonResponse
    {
        $user = $request->user();
        $team = $user?->currentTeam;
        abort_unless($user !== null && $team !== null, 403);
        abort_unless($user->canManageTeam($team) || $user->hasRole('root'), 403);

        $mode = (string) $request->query('view', 'all');
        $search = (string) $request->query('q', '');

        return response()->json($matrix->forTeam($team, $mode, $search));
    }
}
