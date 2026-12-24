<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitVisionUsageRequest;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitVisionAssistantService;
use App\Services\GrowhitVisionSessionService;
use App\Services\TokenUsageLogService;
use App\Services\VoiceRecognitionUsageRecorder;
use Illuminate\Http\JsonResponse;

class GrowhitVisionUsageController extends Controller
{
    public function __invoke(
        GrowhitVisionUsageRequest $request,
        GrowhitVisionSessionService $sessions,
        GrowhitVisionAssistantService $assistant,
        VoiceRecognitionUsageRecorder $voices,
        AiWallet $wallet,
    ): JsonResponse {
        $configured = (string) config('services.growhit_vision.agent_key');
        abort_unless($configured !== '', 503, 'El agente de visión todavía no está configurado.');
        abort_unless(hash_equals($configured, (string) $request->header('X-Growhit-Vision-Agent')), 403);
        $session = $sessions->find($request->string('sessionId')->toString());
        abort_unless($session !== null, 404, 'La sesión de visión venció o no existe.');
        $wallet->assertCanSpend($session['team_id']);

        $demo = $session['demo'];
        $voices->record(
            $session['team_id'],
            $request->integer('audioSeconds'),
            $demo ? 'growhit-vision-demo' : 'growhit-vision',
            $session['user_id'],
            $request->string('sessionId')->toString().':'.$request->string('turnId')->toString(),
        );

        $promptTokens = $request->integer('promptTokens');
        $completionTokens = $request->integer('completionTokens');
        TokenUsageLogService::log(
            teamId: $session['team_id'],
            service: $demo ? 'GrowhitVisionDemoAgent' : 'GrowhitVisionAgent',
            totalTokens: $promptTokens + $completionTokens,
            moduleKey: 'vision',
            inputSize: strlen((string) $request->validated('heard')),
            outputSize: strlen((string) $request->validated('text')),
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            model: $request->validated('model'),
            actorId: $session['user_id'],
        );

        $assistant->recordTurn(
            $request->string('sessionId')->toString(),
            (string) $request->validated('heard'),
            (string) $request->validated('text'),
        );

        return response()->json(['recorded' => true])->header('Cache-Control', 'private, no-store');
    }
}
