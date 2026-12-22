<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionDemoAgentRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAgentService;
use App\Support\DemoTeam;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

class GrowhitVisionDemoAgentController extends Controller
{
    public function __invoke(
        GrowhitVisionDemoAgentRequest $request,
        GrowhitVisionAgentService $vision,
        AiWallet $wallet,
    ): JsonResponse {
        $team = DemoTeam::current();
        abort_unless($team !== null, 503, 'La demo de visión todavía no está configurada.');
        $wallet->assertCanSpend($team->id);

        try
        {
            $result = $vision->turn(
                $team->id,
                null,
                $request->validated('audio'),
                $request->audioSeconds(),
                $request->jpeg(),
                $request->history(),
                true,
            );
        } catch (RuntimeException $error)
        {
            $message = $error->getMessage() === 'Empty transcript.'
                ? 'No se entendió la intervención. Probá de nuevo.'
                : 'No se pudo completar la respuesta del agente.';

            return response()->json(['message' => $message], 502);
        } catch (Throwable)
        {
            return response()->json(['message' => 'No se pudo completar la respuesta del agente.'], 502);
        }

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }
}
