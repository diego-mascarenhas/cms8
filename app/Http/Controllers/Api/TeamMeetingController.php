<?php

namespace App\Http\Controllers\Api;

use App\Enums\MeetingTranscriptStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTeamMeetingRequest;
use App\Jobs\SummarizeMeetingTranscript;
use App\Jobs\TranscribeMeetingTranscript;
use App\Models\Contact;
use App\Models\MeetingTranscript;
use App\Models\Team;
use App\Services\MeetingCalendarSync;
use App\Services\MeetingSummaryService;
use App\Services\MeetingTranscriptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TeamMeetingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $meetings = MeetingTranscript::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->latest()
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $meetings->map(fn (MeetingTranscript $meeting): array => $this->payload($meeting))->values(),
        ]);
    }

    public function store(StoreTeamMeetingRequest $request, MeetingCalendarSync $calendar): JsonResponse
    {
        $team = $this->team($request);
        $validated = $request->validated();
        $participants = $this->participants($request->input('participants'));
        $names = array_column($participants, 'name', 'key');
        $chat = [];
        foreach ($validated['chat'] ?? [] as $message)
        {
            $author = $message['author'];
            if (! isset($names[$author]))
            {
                throw ValidationException::withMessages(['chat' => 'Autor del mensaje desconocido.']);
            }
            $chat[] = [
                'source' => 'chat',
                'speaker' => 'chat:'.$author,
                'label' => $names[$author].' (chat)',
                'text' => trim($message['text']),
            ];
        }

        $audio = $request->file('audio');
        $meeting = MeetingTranscript::withoutGlobalScope('team')->create([
            'team_id' => $team->id,
            'user_id' => $team->user_id,
            'title' => $validated['title'],
            'external_ref' => $validated['external_ref'] ?? null,
            'participants' => $participants,
            'original_filename' => $audio?->getClientOriginalName() ?? '',
            'audio_path' => $audio?->store('meetings/'.$team->id, 'local') ?? '',
            'discard_audio_after_transcription' => $audio !== null && $request->boolean('discard_audio_after_transcription'),
            'turns' => $chat ?: null,
            'transcript' => $audio ? null : MeetingTranscriptService::chatText($chat),
            'language' => isset($validated['language']) ? strtolower($validated['language']) : 'es',
            'status' => $audio ? MeetingTranscriptStatus::Pending : MeetingTranscriptStatus::Ready,
        ]);

        $calendar->sync($meeting);
        if ($audio)
        {
            TranscribeMeetingTranscript::dispatch($meeting->id)->afterResponse();
        } else
        {
            SummarizeMeetingTranscript::dispatch($meeting->id)->afterResponse();
        }

        return response()->json(['data' => $this->payload($meeting)], 201);
    }

    public function summarize(Request $request, MeetingSummaryService $summaries, int $meeting): JsonResponse
    {
        $row = $this->find($request, $meeting);
        if ($row === null)
        {
            return response()->json(['message' => 'La reunión no existe.'], 404);
        }

        $fromColab = is_string($row->external_ref) && str_starts_with($row->external_ref, 'colab:');

        try
        {
            $summaries->summarize($row, createTasks: ! $fromColab);
        } catch (RuntimeException $exception)
        {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $this->payload($row->fresh())]);
    }

    public function show(Request $request, int $meeting): JsonResponse
    {
        $row = $this->find($request, $meeting);
        if ($row === null)
        {
            return response()->json(['message' => 'La reunión no existe.'], 404);
        }

        return response()->json(['data' => $this->payload($row)]);
    }

    public function linkSpeaker(Request $request, MeetingTranscriptService $transcripts, int $meeting): JsonResponse
    {
        $team = $this->team($request);
        $row = $this->find($request, $meeting);
        if ($row === null)
        {
            return response()->json(['message' => 'La reunión no existe.'], 404);
        }

        $validated = $request->validate([
            'speaker' => ['required', 'string', 'max:40'],
            'participant' => ['nullable', 'string', 'max:80'],
            'clear' => ['nullable', 'boolean'],
            'contact_id' => [
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')->where(function ($query) use ($team)
                {
                    $query->where('team_id', $team->id)->whereNull('deleted_at');
                }),
            ],
        ], [
            'speaker.required' => 'Elegí la voz que querés vincular.',
            'contact_id.exists' => 'Esa persona no está en el equipo.',
        ]);

        $participant = $this->participant($row, (string) ($validated['participant'] ?? ''));
        if ($request->filled('participant') && $participant === null)
        {
            return response()->json(['message' => 'Esa persona no participa de este grupo o iniciativa.'], 422);
        }

        if ($request->boolean('clear'))
        {
            $linked = $transcripts->linkSpeaker($row, $validated['speaker'], null);
        } elseif ($participant !== null)
        {
            $email = mb_strtolower($participant['email']);
            $contact = $email === '' ? null : Contact::withoutGlobalScope('team')
                ->where('team_id', $row->team_id)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
            $linked = $transcripts->linkSpeaker($row, $validated['speaker'], $contact?->id, $participant['name'], $participant['email']);
        } else
        {
            $contactId = array_key_exists('contact_id', $validated) && $validated['contact_id'] !== null
                ? (int) $validated['contact_id']
                : null;
            if ($contactId === null)
            {
                return response()->json(['message' => 'Elegí una persona.'], 422);
            }

            $linked = $transcripts->linkSpeaker($row, $validated['speaker'], $contactId);
        }
        if (! $linked)
        {
            return response()->json(['message' => 'Esa voz no está en la reunión.'], 422);
        }

        return response()->json(['data' => $this->payload($row->fresh())]);
    }

    public function syncParticipants(Request $request, int $meeting): JsonResponse
    {
        $row = $this->find($request, $meeting);
        if ($row === null)
        {
            return response()->json(['message' => 'La reunión no existe.'], 404);
        }

        $row->forceFill([
            'participants' => $this->participants($request->input('participants')),
        ])->save();

        return response()->json(['data' => $this->payload($row->fresh())]);
    }

    /**
     * @return list<array{key: string, name: string, email: string}>
     */
    private function participants(mixed $raw): array
    {
        if (is_string($raw))
        {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw))
        {
            return [];
        }

        $rows = [];
        foreach ($raw as $row)
        {
            if (! is_array($row))
            {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $key = trim((string) ($row['key'] ?? ''));
            if ($name === '' || $key === '')
            {
                continue;
            }

            $rows[] = [
                'key' => mb_substr($key, 0, 80),
                'name' => mb_substr($name, 0, 160),
                'email' => mb_substr(trim((string) ($row['email'] ?? '')), 0, 160),
            ];
        }

        return $rows;
    }

    private function team(Request $request): Team
    {
        $team = $request->attributes->get('team');
        if (! $team instanceof Team)
        {
            abort(401, 'Token not provided');
        }

        if (! $team->hasModule('meetings'))
        {
            abort(403, 'Meetings module is disabled.');
        }

        return $team;
    }

    private function find(Request $request, int $meeting): ?MeetingTranscript
    {
        return MeetingTranscript::withoutGlobalScope('team')
            ->where('team_id', $this->team($request)->id)
            ->find($meeting);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(MeetingTranscript $meeting): array
    {
        $contactIds = collect($meeting->turns ?? [])->pluck('contact_id')->filter()->unique()->values();
        $contacts = Contact::withoutGlobalScope('team')
            ->where('team_id', $meeting->team_id)
            ->whereIn('id', $contactIds)
            ->get()
            ->keyBy('id');

        $turns = collect($meeting->turns ?? [])->map(function (array $turn) use ($contacts): array
        {
            $contact = isset($turn['contact_id']) ? $contacts->get($turn['contact_id']) : null;
            $name = $contact ? trim($contact->name.' '.($contact->surname ?? '')) : '';
            $linkedName = trim((string) ($turn['linked_name'] ?? ''));

            return [
                'speaker' => $turn['speaker'] ?? '',
                'label' => $turn['label'] ?? 'Persona',
                'contact_id' => $contact?->id,
                'contact_name' => $name !== '' ? $name : ($linkedName !== '' ? $linkedName : null),
                'linked_name' => $linkedName !== '' ? $linkedName : null,
                'text' => $turn['text'] ?? '',
                'start_seconds' => $turn['start_seconds'] ?? 0,
                'end_seconds' => $turn['end_seconds'] ?? 0,
            ];
        })->values();

        return [
            'id' => $meeting->id,
            'title' => $meeting->title,
            'external_ref' => $meeting->external_ref,
            'status' => $meeting->status->value,
            'language' => $meeting->language,
            'transcript' => $meeting->transcript,
            'turns' => $turns,
            'summary' => $this->summaryForClient($meeting->summary),
            'error' => $meeting->error,
        ];
    }

    /**
     * @return array{key: string, name: string, email: string}|null
     */
    private function participant(MeetingTranscript $meeting, string $key): ?array
    {
        $key = trim($key);
        if ($key === '')
        {
            return null;
        }

        foreach (is_array($meeting->participants) ? $meeting->participants : [] as $row)
        {
            if (! is_array($row) || (string) ($row['key'] ?? '') !== $key)
            {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '')
            {
                return null;
            }

            return [
                'key' => $key,
                'name' => $name,
                'email' => trim((string) ($row['email'] ?? '')),
            ];
        }

        return null;
    }

    private function summaryForClient(mixed $summary): mixed
    {
        if (! is_array($summary))
        {
            return $summary;
        }

        unset($summary['consumption']);

        return $summary;
    }
}
