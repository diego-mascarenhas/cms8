<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitAgentRequest;
use App\Jobs\RunGrowhitAgent;
use App\Models\EnterpriseOrganization;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Services\Billing\AiWallet;
use App\Services\GrowhitDepartmentService;
use App\Services\GrowhitVideoService;
use App\Services\TeamSnapshotService;
use App\Support\AssignableTeamUsers;
use Illuminate\Http\JsonResponse;

class GrowhitAgentController extends Controller
{
    public function __construct(private readonly GrowhitDepartmentService $departments) {}

    public function __invoke(GrowhitAgentRequest $request, TeamSnapshotService $snapshots, GrowhitVideoService $videos): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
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
            $departments = $manager ? [] : $positions->where('responsible_id', $user->id)->pluck('department_id')->all();
            $keys = $this->departments->catalog($team)->keys()->map(fn (int $id): string => (string) $id);
            $items = $runs->whereIn('key', $keys)->orderByDesc('captured_at')->get(['payload'])
                ->map(fn (TeamSnapshot $run): array => $run->payload)
                ->filter(fn (array $run): bool => $manager
                    || ($videos->isReview($run) && $run['shared'])
                    || ($run['peerId'] === $user->id && in_array($run['departmentId'], $departments, true)))
                ->map(fn (array $run): array => $videos->present($run, $user, $manager))->values();

            return response()->json(['runs' => $items])->header('Cache-Control', 'private, no-store');
        }

        $action = $request->validated('action');
        abort_unless($manager || $action === 'answer', 403);
        $departmentId = $request->integer('departmentId');
        $positions->where('department_id', $departmentId);
        $run = $team->getConnection()->transaction(function () use ($request, $team, $runs, $positions, $user, $departmentId, $action, $staff, $snapshots, $manager, $videos): TeamSnapshot
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $department = $this->departments->catalog($team)->get($departmentId);
            abort_unless($department, 404);
            $row = $runs->withKey((string) $departmentId)->lockForUpdate()->first();
            $data = $row?->payload ?? ['version' => 0, 'state' => 'idle'];
            abort_unless($data['version'] === $request->integer('version'), 409);
            if ($action === 'answer' && $videos->isReview($data))
            {
                $data = $videos->respond($data, $user, $manager, $request->validated('text'));
                if ($data['state'] === 'queued')
                {
                    $wallet = app(AiWallet::class);
                    if ($data['stage'] === 'production')
                    {
                        $wallet->assertVideo($team->id, $data['storyboard']);
                    } else
                    {
                        $wallet->assertCanSpend($team->id);
                    }
                }
                $row->update(['payload' => $data, 'captured_at' => now()]);

                return $row;
            }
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
                    'departmentId' => $departmentId, 'department' => $department['name'],
                    'version' => $data['version'], 'brief' => $request->validated('text'),
                    'author' => $user->name, 'peerId' => $peer?->id, 'peer' => $peer?->name,
                ];
                if ($videos->requested($department['name'], $data['brief'], $department['key'] ?? null))
                {
                    $data['stage'] = 'storyboard';
                    $data['authorId'] = $user->id;
                    if ($data['peerId'] === $user->id)
                    {
                        $data['peerId'] = $data['peer'] = null;
                    }
                }
            } elseif ($action === 'answer')
            {
                abort_unless(($data['peerId'] ?? null) === $user->id && $positions->where('responsible_id', $user->id)->exists(), 403);
                abort_unless($data['state'] === 'waiting', 409);
                $data['answer'] = $request->validated('text');
            } else
            {
                abort_unless($active, 409);
            }
            $data['state'] = $action === 'cancel' ? 'cancelled' : 'queued';
            if ($data['state'] === 'queued')
            {
                app(AiWallet::class)->assertCanSpend($team->id);
            }
            $data['version']++;
            if (! $row)
            {
                return $snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_AGENT, $data, (string) $departmentId);
            }
            $row->update(['payload' => $data, 'captured_at' => now()]);

            return $row;
        });

        if ($run->payload['state'] === 'queued')
        {
            $job = RunGrowhitAgent::dispatch($team->id, $run->id, $run->payload['version'], $run->payload['stage'] ?? null);
            if (config('queue.default') === 'sync' || (app()->isLocal() && ! isset($run->payload['stage'])))
            {
                $job->afterResponse();
            }
        }

        return response()->json($videos->present($run->payload, $user, $manager))->header('Cache-Control', 'private, no-store');
    }
}
