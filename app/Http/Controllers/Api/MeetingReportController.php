<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\MeetingReportRequest;
use App\Models\MeetingContribution;
use App\Models\MeetingReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MeetingReportController extends Controller
{
    public function index(MeetingReportRequest $request): JsonResponse
    {
        $reports = $this->reports($request)
            ->select([
                'id', 'title', 'kind', 'journal->started as started', 'journal->duration as duration',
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

    public function store(MeetingReportRequest $request): JsonResponse
    {
        $attributes = $request->safe()->only(['team_id', 'user_id', 'title', 'kind']);
        $attributes['journal'] = json_decode($request->validated('journal'), true, 12, JSON_THROW_ON_ERROR);
        $paths = [];
        $report = new MeetingReport($attributes);
        try
        {
            $report->getConnection()->transaction(function () use ($report, $request, &$paths): void
            {
                $report->save();
                foreach (['audio', 'video'] as $type)
                {
                    $file = $request->validated($type);
                    if (! $file)
                    {
                        continue;
                    }

                    $path = $this->registerRecording($report, $type, $file);
                    $paths[$type.'_path'] = $path;
                    if (! Storage::disk('local')->putFileAs(dirname($path), $file, basename($path), 'private'))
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
            Storage::disk('local')->delete(array_values($paths));
            report($exception);

            return $this->respond(['message' => 'No se pudo guardar el informe.'], 500);
        }

        return $this->detail($report);
    }

    private function registerRecording(MeetingReport $report, string $type, UploadedFile $file): string
    {
        $mime = $file->getMimeType();
        $extension = match ($mime)
        {
            'video/webm', 'audio/webm' => 'webm',
            'video/mp4' => 'mp4',
            default => 'wav',
        };
        $media = $report->media()->create([
            'collection_name' => $type,
            'name' => $type,
            'file_name' => Str::random(40).'.'.$extension,
            'mime_type' => $mime,
            'disk' => 'local',
            'conversions_disk' => 'local',
            'size' => $file->getSize(),
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);

        return $media->getPathRelativeToRoot();
    }

    public function share(MeetingReportRequest $request, int $id): JsonResponse
    {
        $password = $request->validated('password');
        $this->reports($request)->whereKey($id)->update([
            'public_token' => Str::random(64),
            'password_hash' => $password === null ? null : Hash::make($password),
            'expires_at' => $this->timestamp($request->validated('expires_at')),
            'share_media' => $request->validated('share_media'),
            'allow_comments' => $request->validated('allow_comments'),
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
        ]);

        return $this->show($request, $id);
    }

    public function contribute(MeetingReportRequest $request, int $id): JsonResponse
    {
        $report = $this->reports($request)->findOrFail($id);
        $chat = $request->validated('channel') === 'chat';
        $report->contributions()->create([
            'team_id' => $report->team_id,
            'user_id' => $request->user()->id,
            'channel' => $request->validated('channel'),
            'author' => $chat ? $request->user()->name : ($request->validated('author') ?? $request->user()->name),
            'text' => $request->validated('text'),
            'occurred_at' => $chat ? now() : ($this->timestamp($request->validated('occurred_at')) ?? now()),
        ]);

        return $this->detail($report);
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
                'occurred_at' => $entry->occurred_at->toISOString(),
            ]);
        $journal = $report->journal;

        return $this->respond(['data' => $this->row($report, $journal, $contributions->count()) + [
            'journal' => $journal,
            'contributions' => $contributions,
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
            'contributions_count' => $contributionsCount ?? (int) $report->contributions_count,
        ];
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
