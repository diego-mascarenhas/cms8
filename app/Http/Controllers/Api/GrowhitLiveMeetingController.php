<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitLiveMeetingRequest;
use App\Services\Billing\AiWallet;
use App\Services\ElevenLabsRealtimeTranscriber;
use App\Services\GrowhitMeetingAnalysisService;
use App\Services\VoiceRecognitionUsageRecorder;
use Illuminate\Http\JsonResponse;
use Throwable;

class GrowhitLiveMeetingController extends Controller
{
    public function __construct(private readonly AiWallet $wallet) {}

    public function turn(
        GrowhitLiveMeetingRequest $request,
        ElevenLabsRealtimeTranscriber $transcriber,
        VoiceRecognitionUsageRecorder $voices,
    ): JsonResponse {
        $teamId = $request->validated('team_id');
        $this->wallet->assertCanSpend($teamId);

        try
        {
            $text = $transcriber->transcribe($request->validated('audio'));
        } catch (Throwable)
        {
            return response()->json(['message' => 'No se pudo transcribir la intervención.'], 502);
        }

        $voices->record($teamId, $request->audioSeconds(), 'growhit-live', $request->user()->id);

        return response()->json(['text' => $text])->header('Cache-Control', 'private, no-store');
    }

    public function analysis(GrowhitLiveMeetingRequest $request, GrowhitMeetingAnalysisService $analysis): JsonResponse
    {
        $teamId = $request->validated('team_id');
        $this->wallet->assertCanSpend($teamId);

        try
        {
            $result = $analysis->analyze($teamId, $request->validated('turns'), $request->validated('final'), live: true);
        } catch (Throwable)
        {
            return response()->json(['message' => 'No se pudo analizar la reunión.'], 502);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
