<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GameExperienceRequest;
use App\Services\GameExperienceService;
use Illuminate\Http\JsonResponse;

class GameExperienceController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(GameExperienceRequest $request, GameExperienceService $experience): JsonResponse
    {
        $user = $request->user();

        return response()->json($experience->summary($user->currentTeam, $user->id, $request->integer('page', 1)))
            ->header('Cache-Control', 'private, no-store');
    }
}
