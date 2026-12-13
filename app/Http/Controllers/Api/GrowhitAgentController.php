<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitAgentRequest;
use App\Jobs\RunGrowhitAgent;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Services\TeamSnapshotService;
use App\Support\AssignableTeamUsers;
use Illuminate\Http\JsonResponse;

class GrowhitAgentController extends Controller
{
    public function __invoke(GrowhitAgentRequest $request, TeamSnapshotService $snapshots): JsonResponse
    {
        $user = $request->user();
        $team = $user->currentTeam;
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);
        $staff = AssignableTeamUsers::forTeam($team)->keyBy('id');
        abort_unless($staff->has($user->id), 403);
        $manager = $user->canManageTeam($team) && $user->hasAnyRole(['admin', 'root']);
        if ($manager)
        {
            EnsureGrowhitWorkspace::activeTeam($user);
        }

        $positions = EnterpriseOrganization::query()->where('team_id', $team->id);
        $runs = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_AGENT);
        if ($request->isMethod('GET'))
        {
            if (! $manager)
            {
                $departments = $positions->where('responsible_id', $user->id)->pluck('department_id');
                $runs->whereIn('key', $departments->map(fn (int $id): string => (string) $id));
            }
            $items = $runs->orderByDesc('captured_at')->get(['payload'])
                ->map(fn (TeamSnapshot $run): array => $run->payload)
                ->filter(fn (array $run): bool => $manager || $run['peerId'] === $user->id)->values();

            return response()->json(['runs' => $items])->header('Cache-Control', 'private, no-store');
        }

        $action = $request->validated('action');
        abort_unless($manager || $action === 'answer', 403);
        $department = EnterpriseDepartment::query()->findOrFail($request->integer('departmentId'));
        $positions->where('department_id', $department->id);
        $run = $team->getConnection()->transaction(function () use ($request, $team, $runs, $positions, $user, $department, $action, $staff, $snapshots): TeamSnapshot
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $row = $runs->withKey((string) $department->id)->lockForUpdate()->first();
            $data = $row?->payload ?? ['version' => 0, 'state' => 'idle'];
            if ($action === 'answer')
            {
                abort_unless(($data['peerId'] ?? null) === $user->id && $positions->where('responsible_id', $user->id)->exists(), 403);
            }
            abort_unless($data['version'] === $request->integer('version'), 409);
            $active = in_array($data['state'], ['queued', 'working', 'waiting'], true);
            if ($action === 'start')
            {
                abort_if($active, 409);
                $peer = $staff->get($request->integer('peerId'));
                if ($request->filled('peerId'))
                {
                    abort_unless($peer && $positions->where('responsible_id', $peer->id)->exists(), 403);
                }
                $data = [
                    'departmentId' => $department->id, 'department' => $department->name,
                    'version' => $data['version'], 'brief' => $request->validated('text'),
                    'author' => $user->name, 'peerId' => $peer?->id, 'peer' => $peer?->name,
                ];
            } elseif ($action === 'answer')
            {
                abort_unless($data['state'] === 'waiting', 409);
                $data['answer'] = $request->validated('text');
            } else
            {
                abort_unless($active, 409);
            }
            $data['state'] = $action === 'cancel' ? 'cancelled' : 'queued';
            $data['version']++;
            if (! $row)
            {
                return $snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_AGENT, $data, (string) $department->id);
            }
            $row->update(['payload' => $data, 'captured_at' => now()]);

            return $row;
        });

        if ($action !== 'cancel')
        {
            $job = RunGrowhitAgent::dispatch($team->id, $run->id, $run->payload['version']);
            if (app()->isLocal() || config('queue.default') === 'sync')
            {
                $job->afterResponse();
            }
        }

        return response()->json($run->payload)->header('Cache-Control', 'private, no-store');
    }
}
