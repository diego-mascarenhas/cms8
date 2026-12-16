<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MeetingReportRequest;
use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use App\Models\MeetingVote;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitMeetingAnalysisService;
use App\Services\MeetingRecordingStorage;
use App\Services\ScheduledMeetingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class MeetingReportController extends Controller
{
    public function __construct(private readonly MeetingRecordingStorage $recordings) {}

    public function index(MeetingReportRequest $request): JsonResponse
    {
        $reports = $this->reports($request)
            ->select([
                'id', 'title', 'kind', 'recording_mode', 'journal->started as started', 'journal->duration as duration',
                'audio_path', 'video_path', 'public_token', 'password_hash', 'expires_at', 'share_media', 'allow_comments',
            ])
            ->withCount('contributions')
            ->latest()->orderByDesc('id')->paginate(15, page: $request->validated('page', 1));

        return $this->respond([
            'data' => $reports->getCollection()->map(fn (MeetingReport $report): array => $this->row($report)),
            'current_page' => $reports->currentPage(),
            'last_page' => $reports->lastPage(),
        ]);
    }

    public function show(MeetingReportRequest $request, int $id): JsonResponse
    {
        return $this->detail($this->reports($request)->findOrFail($id));
    }

    public function startRecording(MeetingReportRequest $request): JsonResponse
    {
        $this->recordings->checkReady();
        $report = new MeetingReport($request->safe()->only(['team_id', 'user_id']));
        $report->kind = 'live';
        $report->title = 'Grabación · '.now()->format('d/m/Y H:i');
        $report->recording_mode = $request->validated('video') ? 'video' : 'audio';
        $report->journal = [
            'started' => now()->toISOString(), 'duration' => 0, 'speakers' => [], 'turns' => [],
            'chat' => [], 'snapshots' => [], 'warnings' => ['Grabación sin acta. Los archivos pueden estar incompletos.'],
        ];
        $report->save();

        return $this->respond(['data' => ['id' => $report->id]]);
    }

    private function openRecording(MeetingReportRequest $request, int $id): MeetingReport
    {
        return $this->reports($request)->where('kind', 'live')->where('user_id', $request->user()->id)
            ->whereNotNull('recording_mode')->whereNull('public_token')->lockForUpdate()->findOrFail($id);
    }

    public function recordingChunk(MeetingReportRequest $request, int $id): JsonResponse
    {
        $offset = (new MeetingReport)->getConnection()->transaction(function () use ($request, $id): int
        {
            $report = $this->openRecording($request, $id);
            abort_if($report->created_at->lt(now()->subDay()), 410);

            return $this->recordings->append(
                $report,
                $request->validated('type'),
                $request->validated('extension'),
                $request->validated('offset'),
                $request->validated('chunk'),
            );
        });

        return $this->respond(['data' => ['offset' => $offset]]);
    }

    public function media(MeetingReportRequest $request, int $id, string $type): Response
    {
        return $this->recordings->response($this->reports($request)->findOrFail($id), $type, true);
    }

    public function store(MeetingReportRequest $request, ScheduledMeetingService $meetings): JsonResponse
    {
        $attributes = $request->safe()->only(['team_id', 'user_id', 'title', 'kind']);
        $attributes['journal'] = json_decode($request->validated('journal'), true, 12, JSON_THROW_ON_ERROR);
        if ($room = $request->validated('room'))
        {
            $event = $meetings->scheduledEvent($attributes['team_id'], $room);
            $this->authorize('view', $event);
            $attributes['calendar_event_id'] = $event->id;
        }
        if ($request->validated('discussion') !== null)
        {
            $attributes['discussion'] = json_decode($request->validated('discussion'), true, 4, JSON_THROW_ON_ERROR);
        }
        if ($id = $request->validated('recording_id'))
        {
            $report = (new MeetingReport)->getConnection()->transaction(function () use ($request, $id, $attributes): MeetingReport
            {
                $report = $this->openRecording($request, $id);
                $report->recording_mode = null;
                $report->fill($attributes)->save();

                return $report;
            });

            return $this->detail($report);
        }

        $disk = $attributes['kind'] === 'live' && $this->recordings->configured() ? MeetingRecordingStorage::DISK : 'local';
        if ($disk === MeetingRecordingStorage::DISK && ($request->hasFile('audio') || $request->hasFile('video')))
        {
            $this->recordings->checkReady();
        }
        $paths = [];
        $report = new MeetingReport($attributes);
        try
        {
            $report->getConnection()->transaction(function () use ($report, $request, $disk, &$paths): void
            {
                $report->save();
                foreach (['audio', 'video'] as $type)
                {
                    $file = $request->validated($type);
                    if (! $file)
                    {
                        continue;
                    }

                    $path = $this->recordings->register($report, $type, $disk, $file->getMimeType(), $file->getSize())->getPathRelativeToRoot();
                    $paths[$type.'_path'] = $path;
                    if (! Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), 'private'))
                    {
                        throw new RuntimeException('Could not store meeting recording.');
                    }
                }
                if ($paths)
                {
                    $report->update($paths);
                }
            });
        } catch (Throwable $exception)
        {
            if ($paths)
            {
                rescue(fn (): bool => Storage::disk($disk)->delete(array_values($paths)));
            }
            if ($exception instanceof HttpExceptionInterface)
            {
                throw $exception;
            }
            report($exception);

            return $this->respond(['message' => 'No se pudo guardar el informe.'], 500);
        }

        return $this->detail($report);
    }

    public function share(MeetingReportRequest $request, int $id): JsonResponse
    {
        $password = $request->validated('password');
        $report = $this->reports($request)->whereNull('recording_mode')->findOrFail($id);
        $allowVotes = $request->validated('allow_votes', false);
        if ($allowVotes && ! $report->feedbackTargets())
        {
            return $this->respond(['message' => 'Para votar hace falta un acta en vivo con temas o puntos en la síntesis.'], 422);
        }
        $report->update([
            'public_token' => Str::random(64),
            'password_hash' => $password === null ? null : Hash::make($password),
            'expires_at' => $this->timestamp($request->validated('expires_at')),
            'share_media' => $request->validated('share_media'),
            'allow_comments' => $request->validated('allow_comments'),
            'allow_votes' => $allowVotes,
        ]);

        return $this->show($request, $id);
    }

    public function revoke(MeetingReportRequest $request, int $id): JsonResponse
    {
        $this->reports($request)->whereKey($id)->update([
            'public_token' => null,
            'password_hash' => null,
            'expires_at' => null,
            'share_media' => false,
            'allow_comments' => false,
            'allow_votes' => false,
        ]);

        return $this->show($request, $id);
    }

    public function contribute(MeetingReportRequest $request, int $id): JsonResponse
    {
        $report = $this->reports($request)->findOrFail($id);
        $chat = $request->validated('channel') === 'chat';
        $target = $request->validated('target');
        $context = $target ? ($report->feedbackTargets()[$target] ?? null) : [];
        if ($context === null)
        {
            return $this->respond(['message' => 'El tema cambió. Actualizá el informe y elegí el punto de nuevo.'], 422);
        }
        $report->contributions()->create([
            ...$context,
            'team_id' => $report->team_id,
            'user_id' => $request->user()->id,
            'channel' => $request->validated('channel'),
            'author' => $chat ? $request->user()->name : ($request->validated('author') ?? $request->user()->name),
            'text' => $request->validated('text'),
            'occurred_at' => $chat ? now() : ($this->timestamp($request->validated('occurred_at')) ?? now()),
        ]);

        return $this->detail($report);
    }

    public function synthesize(
        MeetingReportRequest $request,
        int $id,
        GrowhitMeetingAnalysisService $analysis,
        AiWallet $wallet,
    ): JsonResponse {
        $report = $this->reports($request)->findOrFail($id);

        return Cache::lock('meeting-report-synthesis:'.$report->id, 120)->get(function () use ($report, $analysis, $wallet): JsonResponse
        {
            $journal = $report->journal;
            $snapshots = $journal['snapshots'];
            $received = max([$journal['duration'], ...array_column($snapshots, 'received')]);
            if ($snapshots && $snapshots[array_key_last($snapshots)]['final'])
            {
                array_pop($snapshots);
            }
            if (count($snapshots) >= MeetingReportRequest::MAX_SNAPSHOTS)
            {
                return $this->respond(['message' => 'El informe ya alcanzó el límite de análisis.'], 422);
            }

            $turns = $analysis->synthesisTurns($report);
            $wallet->assertCanSpend($report->team_id);
            try
            {
                $result = $analysis->analyze($report->team_id, $turns, true);
            } catch (Throwable)
            {
                return $this->respond(['message' => 'No se pudo actualizar la síntesis. Los aportes siguen guardados.'], 502);
            }
            if (empty($result['topics']))
            {
                return $this->respond(['message' => 'La IA no devolvió conclusiones por tema. Se conserva el informe anterior.'], 502);
            }

            unset($result['discussion']);
            $snapshots[] = $result + ['received' => $received, 'final' => true];
            $journal['snapshots'] = $snapshots;
            if (strlen(json_encode($journal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > MeetingReportRequest::MAX_JOURNAL_BYTES)
            {
                return $this->respond(['message' => 'La síntesis supera el límite del informe. Se conserva el informe anterior.'], 422);
            }
            $report->update(['journal' => $journal]);

            return $this->detail($report->refresh());
        }) ?: $this->respond(['message' => 'La síntesis de este informe ya está en curso.'], 409);
    }

    private function timestamp(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value)->setTimezone(config('app.timezone'));
    }

    /** @return Builder<MeetingReport> */
    private function reports(MeetingReportRequest $request): Builder
    {
        return MeetingReport::query()->where('team_id', $request->validated('team_id'));
    }

    private function detail(MeetingReport $report): JsonResponse
    {
        $contributions = $report->contributions()->orderBy('occurred_at')->orderBy('id')->get()
            ->map(fn (MeetingContribution $entry): array => [
                'id' => $entry->id,
                'author' => $entry->author,
                'channel' => $entry->channel,
                'text' => $entry->text,
                ...($entry->topic !== null ? ['topic' => $entry->topic] : []),
                ...($entry->point !== null ? ['point' => $entry->point] : []),
                'occurred_at' => $entry->occurred_at->toISOString(),
            ]);
        $journal = $report->journal;

        return $this->respond(['data' => $this->row($report, $journal, $contributions->count()) + [
            'journal' => $journal,
            'contributions' => $contributions,
            ...($report->kind === 'live' ? [
                'calendar_event_id' => $report->calendar_event_id,
                'targets' => $report->feedbackTargets(),
                'discussion' => $report->discussion ?? [],
                'allow_votes' => (bool) $report->allow_votes,
                'votes' => $report->votes()->with('user:id,name')->orderBy('id')->get()
                    ->map(fn (MeetingVote $vote): array => [
                        'topic' => $vote->topic,
                        ...($vote->point !== null ? ['point' => $vote->point] : []),
                        'author' => $vote->user?->name ?? 'Cuenta eliminada',
                        'vote' => $vote->vote,
                    ]),
            ] : []),
        ]]);
    }

    private function row(MeetingReport $report, ?array $journal = null, ?int $contributionsCount = null): array
    {
        return [
            'id' => $report->id,
            'title' => $report->title,
            'kind' => $report->kind,
            'started' => $journal['started'] ?? $report->started,
            'duration' => (float) ($journal['duration'] ?? $report->duration),
            'public_url' => $report->public_token && ! $report->expires_at?->lte(now())
                ? route('meeting-report.public', ['token' => $report->public_token]) : null,
            'expires_at' => $report->expires_at?->toISOString(),
            'has_password' => $report->password_hash !== null,
            'share_media' => (bool) $report->share_media,
            'allow_comments' => (bool) $report->allow_comments,
            'has_audio' => $report->audio_path !== null,
            'has_video' => $report->video_path !== null,
            ...($report->recording_mode ? ['recording_open' => true] : []),
            'contributions_count' => $contributionsCount ?? (int) $report->contributions_count,
        ];
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
