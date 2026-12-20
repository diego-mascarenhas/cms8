<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitAssignmentRequest;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\User;
use App\Policies\ProjectPolicy;
use App\Services\GrowhitDepartmentService;
use App\Support\AssignableTeamUsers;
use Illuminate\Http\JsonResponse;

class GrowhitAssignmentController extends Controller
{
    public function __construct(private readonly GrowhitDepartmentService $departments) {}

    public function __invoke(GrowhitAssignmentRequest $request, GrowhitGameController $game): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        return $team->getConnection()->transaction(function () use ($request, $team, $game): JsonResponse
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            if ($request->validated('action') === 'move')
            {
                $this->move($request, $team);
            } else
            {
                $member = AssignableTeamUsers::forTeam($team)->firstWhere('id', $request->integer('responsibleId'));
                abort_unless($member, 403);
                if (in_array($request->validated('action'), ['position', 'replace'], true))
                {
                    $this->position($request, $team, $member);
                } else
                {
                    $this->task($request, $team, $member);
                }
            }

            return $game->show($request);
        });
    }

    private function position(GrowhitAssignmentRequest $request, Team $team, User $member): void
    {
        $enabled = $this->departments->catalog($team)->keys();
        $positions = EnterpriseOrganization::query()->where('team_id', $team->id)->whereIn('department_id', $enabled);
        if ($request->validated('action') === 'replace')
        {
            $position = $positions->lockForUpdate()->findOrFail($request->integer('recordId'));
            $this->authorize('update', $position->department);
            abort_unless((int) $position->responsible_id === $request->integer('previousId'), 409);
            $position->update(['responsible_id' => $member->id]);

            return;
        }

        $department = EnterpriseDepartment::query()->whereKey($enabled)->findOrFail($request->integer('departmentId'));
        $this->authorize('update', $department);
        $positions->where('department_id', $department->id);
        $title = $request->validated('title');
        abort_if((clone $positions)->where('responsible_id', $member->id)->where('name', $title)->exists(), 409);
        EnterpriseOrganization::query()->create([
            'team_id' => $team->id, 'department_id' => $department->id,
            'name' => $title, 'description' => $title, 'responsible_id' => $member->id,
            'time_allocation' => $request->validated('hours').' h semanales',
            'order' => (int) $positions->max('order') + 1,
        ]);
    }

    private function move(GrowhitAssignmentRequest $request, Team $team): void
    {
        $enabled = $this->departments->catalog($team)->keys();
        $position = EnterpriseOrganization::query()->where('team_id', $team->id)->whereIn('department_id', $enabled)
            ->lockForUpdate()->findOrFail($request->integer('recordId'));
        $this->authorize('update', $position->department);
        $current = $position->responsible_id === null ? null : (int) $position->responsible_id;
        $previous = $request->filled('previousId') ? $request->integer('previousId') : null;
        abort_unless($current === $previous, 409);
        $department = EnterpriseDepartment::query()->whereKey($enabled)->findOrFail($request->integer('departmentId'));
        $this->authorize('update', $department);
        abort_if((int) $position->department_id === (int) $department->id, 409);
        if ($position->responsible_id)
        {
            abort_if(EnterpriseOrganization::query()->where('team_id', $team->id)
                ->where('department_id', $department->id)
                ->where('responsible_id', $position->responsible_id)
                ->where('name', $position->name)
                ->exists(), 409);
        }
        $position->update([
            'department_id' => $department->id,
            'order' => (int) EnterpriseOrganization::query()->where('team_id', $team->id)
                ->where('department_id', $department->id)->max('order') + 1,
        ]);
    }

    private function task(GrowhitAssignmentRequest $request, Team $team, User $member): void
    {
        $user = $request->user();
        $projects = ProjectPolicy::getQueryFilter($user)(Project::query())->where('team_id', $team->id);
        $task = null;
        $project = null;
        if ($request->validated('action') === 'reassign')
        {
            $task = Task::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($request->integer('recordId'));
            abort_unless($task->board_id && $task->canChangeStatus($user), 403);
            $project = $projects->where('board_id', $task->board_id)->firstOrFail();
            abort_unless((int) $project->responsible_id === (int) $user->id, 403);
            abort_unless((int) $task->responsible_id === $request->integer('previousId'), 409);
        } elseif ($request->filled('projectId'))
        {
            $project = $projects->findOrFail($request->integer('projectId'));
        }

        if ($project)
        {
            $this->authorize('view', $project);
            abort_unless($project->board_id && TaskBoard::query()->where('team_id', $team->id)->whereKey($project->board_id)->exists(), 422);
            if ($member->membership?->role === 'collaborator')
            {
                abort_unless($project->participants()->whereKey($member->id)->exists(), 403);
            }
        }
        if ($task)
        {
            $task->update(['responsible_id' => $member->id]);

            return;
        }
        $due = $request->validated('due');
        abort_if($project?->date_end && $due > $project->date_end->toDateString(), 422);
        $status = TaskStatus::query()->where('name', 'TO_DO')->firstOrFail();
        Task::query()->create([
            'team_id' => $team->id, 'board_id' => $project?->board_id, 'status_id' => $status->id,
            'title' => $request->validated('title'), 'responsible_id' => $member->id,
            'estimated_hours' => $request->validated('hours'), 'start_date' => today(), 'due_date' => $due,
            'order' => $project ? (int) Task::query()->where('board_id', $project->board_id)->max('order') + 1 : 0,
        ]);
    }
}
