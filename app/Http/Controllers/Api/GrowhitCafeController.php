<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitCafeRequest;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Services\TeamSnapshotService;
use Illuminate\Http\JsonResponse;

class GrowhitCafeController extends Controller
{
    public function __invoke(GrowhitCafeRequest $request, TeamSnapshotService $snapshots): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);
        $query = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_CAFE);
        $topicId = $request->integer('topicId');
        if ($request->isMethod('GET'))
        {
            $topics = $query->when($topicId, fn ($query) => $query->whereKey($topicId))
                ->orderByDesc('captured_at')->orderByDesc('id')->get(['id', 'payload']);
            abort_if($topicId && $topics->isEmpty(), 404);

            return response()->json(['topics' => $topics->map(function (TeamSnapshot $topic) use ($topicId): array
            {
                $data = $topic->payload;
                if (! $topicId)
                {
                    $data['messages'] = array_slice($data['messages'], -1);
                }

                return ['id' => $topic->id] + $data;
            })])->header('Cache-Control', 'private, no-store');
        }

        $topic = $team->getConnection()->transaction(function () use ($request, $team, $user, $snapshots, $query, $topicId): TeamSnapshot
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $action = $request->validated('action');
            abort_unless($action === 'message' || ($user->canManageTeam($team) && $user->hasAnyRole(['admin', 'root'])), 403);
            $topic = $topicId ? (clone $query)->findOrFail($topicId) : null;
            $data = $topic?->payload ?? ['archived' => false, 'version' => 0, 'messages' => []];
            abort_unless($data['version'] === $request->integer('version'), 409);
            abort_unless($data['archived'] === ($action === 'reopen'), 409);

            if ($action === 'message')
            {
                $data['messages'][] = [
                    'author' => $user->name, 'senderId' => $user->id,
                    'text' => $request->validated('text'), 'at' => now()->toISOString(),
                ];
                $data['messages'] = array_slice($data['messages'], -50);
            } else
            {
                $data['version']++;
                if ($action === 'create' || $action === 'edit')
                {
                    $name = $request->validated('name');
                    $others = $query->get(['id', 'payload']);
                    abort_if(! $topic && $others->count() >= 30, 422);
                    abort_if($others->contains(fn (TeamSnapshot $row): bool => $row->id !== $topicId
                        && mb_strtolower($row->payload['name']) === mb_strtolower($name)), 422);
                    $data['name'] = $name;
                    $data['description'] = $request->validated('description') ?? '';
                } else
                {
                    $data['archived'] = $action === 'archive';
                }
            }
            if (! $topic)
            {
                return $snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_CAFE, $data);
            }
            $topic->update(['payload' => $data, 'captured_at' => now()]);

            return $topic;
        });

        return response()->json(['id' => $topic->id] + $topic->payload)->header('Cache-Control', 'private, no-store');
    }
}
