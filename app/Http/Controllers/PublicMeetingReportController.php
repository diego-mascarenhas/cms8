<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePublicMeetingCommentRequest;
use App\Http\Requests\UnlockPublicMeetingReportRequest;
use App\Models\MeetingReport;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PublicMeetingReportController extends Controller
{
    private const MEDIA_TYPES = [
        'audio' => ['wav' => 'audio/wav', 'webm' => 'audio/webm', 'mp4' => 'audio/mp4', 'ogg' => 'audio/ogg'],
        'video' => ['mp4' => 'video/mp4', 'webm' => 'video/webm'],
    ];

    public function __construct()
    {
        $this->middleware(function (Request $request, Closure $next): Response
        {
            $response = $this->accessReport($request, $next);
            $response->headers->add([
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'self'; script-src 'nonce-{$request->attributes->get('reportNonce')}'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
            ]);

            return $response;
        });
    }

    private function accessReport(Request $request, Closure $next): Response
    {
        $request->attributes->set('reportNonce', base64_encode(random_bytes(18)));
        $token = $request->route('token');
        $report = MeetingReport::withoutGlobalScope('team')
            ->when(
                ! $request->routeIs('meeting-report.public', 'meeting-report.print'),
                fn ($query) => $query->select(['id', 'team_id', 'public_token', 'password_hash', 'expires_at', 'allow_comments', 'share_media', 'audio_path', 'video_path']),
            )
            ->where('public_token', $token)->first();

        if (! $report || ! hash_equals($report->public_token, $token) || $report->expires_at?->lte(now()))
        {
            return response('Enlace no disponible.', 404);
        }

        $unlock = $request->routeIs('meeting-report.unlock');
        if (! $unlock && $report->password_hash && ! $request->session()->has($this->sessionKey($report)))
        {
            return $request->routeIs('meeting-report.public', 'meeting-report.print')
                ? response()->view('meeting-report.locked', compact('token'))
                : response('Este informe requiere contraseña.', 403);
        }

        if ($request->routeIs('meeting-report.comment') && ! $report->allow_comments)
        {
            return response('La conversación está cerrada.', 403);
        }

        $request->attributes->set('meetingReport', $report);
        if ($request->isMethod('POST'))
        {
            $key = $request->route()->getName().':'.$report->id.':'.$request->ip();

            return RateLimiter::attempt($key, $unlock ? 5 : 10, fn (): Response => $next($request))
                ?: response('Demasiados intentos. Vuelve a intentarlo en un minuto.', 429, ['Retry-After' => RateLimiter::availableIn($key)]);
        }

        return $next($request);
    }

    private function sessionKey(MeetingReport $report): string
    {
        return 'meeting-report.'.hash('sha256', $report->id.':'.$report->public_token.':'.$report->password_hash);
    }

    public function unlock(UnlockPublicMeetingReportRequest $request, string $token): RedirectResponse
    {
        $report = $request->attributes->get('meetingReport');
        $redirect = redirect()->route('meeting-report.public', $token);

        if ($report->password_hash && ! Hash::check($request->validated('password'), $report->password_hash))
        {
            return $redirect->withErrors(['password' => 'La contraseña no es correcta.']);
        }

        $request->session()->regenerate();
        $request->session()->put($this->sessionKey($report), true);

        return $redirect;
    }

    public function comment(StorePublicMeetingCommentRequest $request, string $token): RedirectResponse
    {
        $report = $request->attributes->get('meetingReport');
        $report->contributions()->create([
            'team_id' => $report->team_id,
            'user_id' => null,
            'channel' => 'public_chat',
            'author' => $request->validated('author'),
            'text' => $request->validated('text'),
            'occurred_at' => now(),
        ]);

        return redirect()->to(route('meeting-report.public', $token).'#continuacion');
    }

    public function contributions(Request $request): View
    {
        return view('meeting-report.contributions', [
            'contributions' => $this->messages($request->attributes->get('meetingReport')),
        ]);
    }

    private function messages(MeetingReport $report): Collection
    {
        return $report->contributions()->withoutGlobalScope('team')
            ->where('team_id', $report->team_id)
            ->orderBy('occurred_at')->orderBy('id')->get();
    }

    public function media(Request $request, string $token, string $type): Response
    {
        $report = $request->attributes->get('meetingReport');
        $path = $report->{$type.'_path'};
        $extension = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        $mime = self::MEDIA_TYPES[$type][$extension] ?? null;
        if (! $report->share_media || ! $mime)
        {
            return response('', 404);
        }

        $media = $report->getFirstMedia($type);
        if (! $media || $media->disk !== 'local' || $media->getPathRelativeToRoot() !== $path)
        {
            return response('', 404);
        }

        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($path));
        if (! $root || ! $file || $file !== $root.DIRECTORY_SEPARATOR.$path || ! is_file($file))
        {
            return response('', 404);
        }

        return response()->file($file, ['Content-Type' => $mime])
            ->setContentDisposition('inline', $type.'.'.$extension);
    }

    public function show(Request $request, string $token): View
    {
        $report = $request->attributes->get('meetingReport');
        $journal = $report->journal;
        $print = $request->routeIs('meeting-report.print');
        $snapshots = collect($journal['snapshots'])->sortBy('received')->values();
        $events = collect($journal['turns'])->concat($journal['chat'] ?? [])
            ->sortBy(fn (array $event): float => $event['start'] ?? $event['at']);

        return view('meeting-report.show', [
            'report' => $report,
            'token' => $token,
            'print' => $print,
            'journal' => $journal,
            'chatOnly' => $report->kind === 'live' && ! $journal['turns'] && ! $report->audio_path && ! $report->video_path,
            'summary' => $snapshots->last(fn (array $snapshot): bool => $snapshot['final']) ?? $snapshots->last(),
            'snapshots' => $snapshots,
            'events' => $events,
            'stats' => $this->participation($journal),
            'contributions' => $this->messages($report),
            'clock' => static fn (float $seconds): string => sprintf('%02d:%02d', intdiv((int) $seconds, 60), (int) $seconds % 60),
            'labels' => [
                'decision' => 'Decisión', 'task' => 'Tarea', 'question' => 'Pregunta abierta',
                'agreement' => 'Acuerdo', 'disagreement' => 'Desacuerdo', 'tone' => 'Tono del diálogo', 'topic' => 'Tema',
            ],
        ]);
    }

    /** @return array{speakers: array, silence: float, overlaps: array} */
    private function participation(array $journal): array
    {
        $speakers = [];
        foreach ($journal['speakers'] as $speaker)
        {
            $speakers[$speaker['name']] = $speaker + ['seconds' => 0.0, 'count' => 0];
        }

        $messageCounts = array_count_values(array_column($journal['chat'] ?? [], 'author'));
        foreach ($messageCounts as $name => $count)
        {
            $speakers[$name] ??= ['name' => $name, 'role' => '', 'seconds' => 0.0, 'count' => 0];
            $speakers[$name]['messages'] = $count;
        }

        $edges = [];
        foreach ($journal['turns'] as $turn)
        {
            $name = $turn['speaker'];
            $speakers[$name] ??= ['name' => $name, 'role' => '', 'seconds' => 0.0, 'count' => 0];
            $speakers[$name]['seconds'] += $turn['end'] - $turn['start'];
            $speakers[$name]['count']++;
            $edges[] = [$turn['start'], $name, 1];
            $edges[] = [$turn['end'], $name, -1];
        }

        $total = array_sum(array_column($speakers, 'seconds'));
        foreach ($speakers as $name => $speaker)
        {
            $speakers[$name]['share'] = $total ? round(100 * $speaker['seconds'] / $total, 1) : 0;
        }

        usort($edges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $active = [];
        $overlaps = [];
        $silence = $last = 0.0;
        foreach ($edges as [$time, $name, $delta])
        {
            if (! $active)
            {
                $silence += $time - $last;
            } elseif ($time > $last && count($active) > 1)
            {
                $overlaps[] = ['start' => $last, 'end' => $time, 'speakers' => array_keys($active)];
            }

            $active[$name] = ($active[$name] ?? 0) + $delta;
            if ($active[$name] === 0)
            {
                unset($active[$name]);
            }
            $last = $time;
        }
        $silence += max(0, $journal['duration'] - $last);

        return compact('speakers', 'silence', 'overlaps');
    }
}
