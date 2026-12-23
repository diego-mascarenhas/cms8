<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitVisionSessionRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use Illuminate\Http\JsonResponse;

class GrowhitVisionSessionController extends Controller
{
    public function __invoke(
        GrowhitVisionSessionRequest $request,
        GrowhitVisionSessionService $sessions,
        GrowhitVisionAssistantService $assistant,
        AiWallet $wallet,
    ): JsonResponse {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);
        $wallet->assertCanSpend($team->id);
        $sessionId = $sessions->open($team->id, $user->id, false);
        $assistant->prepare($sessionId);

        return response()->json([
            'sessionId' => $sessionId,
        ])->header('Cache-Control', 'private, no-store');
    }
}
