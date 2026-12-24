<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionDemoSessionRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use App\Support\DemoTeam;
use Illuminate\Http\JsonResponse;

class GrowhitVisionDemoSessionController extends Controller
{
    public function __invoke(
        GrowhitVisionDemoSessionRequest $request,
        GrowhitVisionSessionService $sessions,
        GrowhitVisionAssistantService $assistant,
        AiWallet $wallet,
    ): JsonResponse {
        $team = DemoTeam::current();
        abort_unless($team !== null, 503, 'La demo de visión todavía no está configurada.');
        $wallet->assertCanSpend($team->id);
        $sessionId = $sessions->open($team->id, null, true);
        $assistant->prepare($sessionId);

        return response()->json([
            'sessionId' => $sessionId,
        ])->header('Cache-Control', 'no-store, private');
    }
}
