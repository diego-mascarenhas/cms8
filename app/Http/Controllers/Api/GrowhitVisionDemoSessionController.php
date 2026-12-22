<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionDemoSessionRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionSessionService;
use App\Support\DemoTeam;
use Illuminate\Http\JsonResponse;

class GrowhitVisionDemoSessionController extends Controller
{
    public function __invoke(
        GrowhitVisionDemoSessionRequest $request,
        GrowhitVisionSessionService $sessions,
        AiWallet $wallet,
    ): JsonResponse {
        $team = DemoTeam::current();
        abort_unless($team !== null, 503, 'La demo de visión todavía no está configurada.');
        $wallet->assertCanSpend($team->id);

        return response()->json([
            'sessionId' => $sessions->open($team->id, null, true),
        ])->header('Cache-Control', 'no-store, private');
    }
}
