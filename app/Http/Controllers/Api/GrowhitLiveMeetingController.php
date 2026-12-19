<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GrowhitLiveMeetingRequest;
use App\Http\Requests\Api\MeetingInvitationRequest;
use App\Models\CalendarEvent;
use App\Services\Billing\AiWallet;
use App\Services\ElevenLabsRealtimeTranscriber;
use App\Services\GrowhitMeetingAnalysisService;
use App\Services\ScheduledMeetingService;
use App\Services\VoiceRecognitionUsageRecorder;
use Illuminate\Http\JsonResponse;
use Throwable;

class GrowhitLiveMeetingController extends Controller
{
    public function __construct(private readonly AiWallet $wallet, private readonly ScheduledMeetingService $meetings) {}

    public function invitation(MeetingInvitationRequest $request): JsonResponse
    {
        return response()->json($this->meetings->guest($request->validated('invitation')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function scheduled(GrowhitLiveMeetingRequest $request): JsonResponse
    {
        $event = $this->meetings->event($request->validated('team_id'), $request->validated('room'));
        $this->authorize('view', $event);

        return response()->json($this->roomPayload($event, $request->user()->can('update', $event) && $event->end->isFuture()) + [
            'name' => $request->user()->name,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function close(GrowhitLiveMeetingRequest $request): JsonResponse
    {
        $event = $this->meetings->event($request->validated('team_id'), $request->validated('room'));
        $this->authorize('update', $event);
        $event = $this->meetings->close($event);

        return response()->json($this->roomPayload($event, false) + [
            'name' => $request->user()->name,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{room: string, objectives: list<string>, title: string, ends_at: string, can_close: bool} */
    private function roomPayload(CalendarEvent $event, bool $canClose): array
    {
        return [
            'room' => $event->meeting_room,
            'objectives' => $event->meeting_objectives ?? [],
            'title' => $event->title,
            'ends_at' => $event->end->toIso8601String(),
            'can_close' => $canClose,
        ];
    }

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
        $objectives = [];
        if ($room = $request->validated('room'))
        {
            $event = $this->meetings->event($teamId, $room);
            $this->authorize('view', $event);
            $objectives = $event->meeting_objectives ?? [];
        }
        $this->wallet->assertCanSpend($teamId);

        try
        {
            $result = $analysis->analyze(
                $teamId,
                $request->validated('turns'),
                $request->validated('final'),
                live: true,
                objectives: $objectives,
            );
        } catch (Throwable)
        {
            return response()->json(['message' => 'No se pudo analizar la reunión.'], 502);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
