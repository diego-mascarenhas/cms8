<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitVisionAgentRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAgentService;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

class GrowhitVisionAgentController extends Controller
{
    public function __invoke(
        GrowhitVisionAgentRequest $request,
        GrowhitVisionAgentService $vision,
        AiWallet $wallet,
    ): JsonResponse {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);
        $wallet->assertCanSpend($team->id);

        try
        {
            $result = $vision->turn(
                $team->id,
                $user->id,
                $request->validated('audio'),
                $request->audioSeconds(),
                $request->jpeg(),
                $request->history(),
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

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
