<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Http\Requests\Api\GrowhitChatRequest;
use App\Http\Requests\Api\GrowhitDepartmentRequest;
use App\Http\Requests\Api\GrowhitTeammateInviteRequest;
use App\Http\Requests\Api\GrowhitTeamMemberRequest;
use App\Http\Requests\Api\SaveGrowhitSimulationRequest;
use App\Http\Requests\Api\UpdateGrowhitTaskStatusRequest;
use App\Models\Contact;
use App\Models\Enterprise;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\List60;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\User;
use App\Policies\ClientPolicy;
use App\Policies\ProjectPolicy;
use App\Services\GameExperienceService;
use App\Services\GrowhitDepartmentService;
use App\Services\GrowhitPlayerRegistration;
use App\Services\PaidAds\PaidAdCampaignApiService;
use App\Services\TeamSnapshotService;
use App\Support\AssignableTeamUsers;
use App\Support\JetstreamTeamRoleSynchronizer;
use App\Support\SearchNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GrowhitGameController extends Controller
{
    public function __construct(
        private readonly TeamSnapshotService $snapshots,
        private readonly GrowhitDepartmentService $departments,
        private readonly JetstreamTeamRoleSynchronizer $roleSynchronizer,
    ) {}

    public function inviteTeammate(GrowhitTeammateInviteRequest $request, GrowhitPlayerRegistration $players): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        $players->inviteTeammate(
            $user,
            $request->validated('email'),
            $request->integer('departmentId'),
            $request->validated('title'),
            (float) $request->validated('hours'),
            $request->validated('game_url'),
        );

        return response()->json(['success' => true], 202);
    }

    public function updateMember(GrowhitTeamMemberRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        $member = $this->managedMember($team, $request->integer('memberId'));
        abort_if((int) $member->id === (int) $team->user_id, 422, 'No se puede cambiar el rol del dueño del equipo.');

        $role = $request->validated('role');
        $member->teams()->updateExistingPivot($team->id, ['role' => $role]);
        $this->roleSynchronizer->sync($member->fresh(), $role);
        $this->forgetTeamMembers($request, $team);

        return $this->show($request);
    }

    public function removeMember(GrowhitTeamMemberRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        $member = $this->managedMember($team, $request->integer('memberId'));
        abort_if((int) $member->id === (int) $user->id, 422, 'No podés quitarte a vos mismo.');
        abort_if((int) $member->id === (int) $team->user_id, 422, 'No se puede quitar al dueño del equipo.');

        return $team->getConnection()->transaction(function () use ($request, $team, $member): JsonResponse
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $member->teams()->detach($team->id);
            $this->roleSynchronizer->syncFromRemainingMemberships($member->fresh(), $team);
            $this->forgetTeamMembers($request, $team);

            return $this->show($request);
        });
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::playableTeam($user);
        $staff = AssignableTeamUsers::forTeam($team);
        $manageDepartments = $user->canManageTeam($team) && $user->hasAnyRole(['admin', 'root'])
            && $user->can('create', EnterpriseDepartment::class) && $user->can('update', new EnterpriseDepartment);
        $catalog = $this->departments->catalog($team, includeDisabled: $manageDepartments)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
        $departments = $catalog->where('enabled', true);
        $processes = EnterpriseOrganization::query()
            ->where('team_id', $team->id)
            ->whereIn('department_id', $departments->keys())
            ->orderBy('order')->orderBy('id')
            ->get(['id', 'department_id', 'name', 'responsible_id', 'time_allocation']);

        $clients = ClientPolicy::getQueryFilter($user)(Enterprise::query()->clients())
            ->orderBy('name')->get(['id', 'name', 'responsible_id']);
        $projects = $this->teamProjects($team)
            ->orderByDesc('id')->get(['id', 'name', 'enterprise_id', 'board_id', 'responsible_id']);
        $boards = ProjectPolicy::getQueryFilter($user)(Project::query())
            ->whereNotNull('board_id')->pluck('board_id')->flip();
        $tasks = $this->visibleTasks($team, $boards->keys()->all())
            ->with('status:id,name')->orderBy('id')
            ->get(['id', 'board_id', 'title', 'estimated_hours', 'status_id', 'responsible_id', 'due_date']);

        $finance = $user->can('viewAny', Payment::class)
            ? $this->snapshots->latest($team->id, TeamSnapshot::TYPE_FINANCE_DASHBOARD, 'year:'.now()->year)
            : null;
        $saved = $this->savedGame($team, $user);

        return response()->json([
            'team' => ['id' => $team->id, 'name' => $team->name],
            'userId' => $user->id,
            'role' => $user->id === $team->user_id ? 'owner' : $user->roleOnTeam($team),
            'permissions' => [
                'departments' => $user->can('viewAny', EnterpriseDepartment::class),
                'manageDepartments' => $manageDepartments,
                'projects' => true,
                'roles' => $user->canManageTeam($team),
                'finance' => $user->can('viewAny', Payment::class),
            ],
            'metrics' => [
                'leads' => $this->teamLeads($team)->count(),
                'clients' => $clients->count(),
                'opportunities' => $this->teamFollowUps($team)->count(),
                'projects' => $this->relevantTeamProjects($team)->count(),
                'orders' => Order::query()->where('team_id', $team->id)->count(),
            ],
            'departments' => $departments->values(),
            'disabledDepartments' => $catalog->where('enabled', false)->values(),
            'processes' => $processes,
            'people' => $staff->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'canChat' => $member->id !== $user->id,
                'role' => $member->id === $team->user_id ? 'owner' : $member->membership?->role,
            ]),
            'clients' => $clients->map(fn (Enterprise $client): array => $client->only(['id', 'name', 'responsible_id'])),
            'projects' => $projects->map(fn (Project $project): array => $project->only(['id', 'name', 'enterprise_id', 'board_id', 'responsible_id'])),
            'statuses' => TaskStatus::query()->orderBy('order')->get(['id', 'name']),
            'tasks' => $tasks->map(fn (Task $task): array => [
                'id' => $task->id,
                'board_id' => $task->board_id,
                'standalone' => ! $boards->has($task->board_id),
                'status_id' => $task->status_id,
                'canChangeStatus' => $task->canChangeStatus($user),
                'title' => $task->title,
                'responsible_id' => $task->responsible_id,
                'hours' => (float) $task->estimated_hours,
                'due' => $task->due_date?->toDateString(),
                'status' => $task->status?->name,
            ]),
            'finance' => $finance ? [
                'capturedAt' => $finance->captured_at->toIso8601String(),
                'currency' => data_get($finance->payload, 'cash_position.reporting_currency'),
                'cash' => data_get($finance->payload, 'cash_position.liquid_assets'),
                'income' => data_get($finance->payload, 'flow_projection.avg_monthly_income'),
                'expense' => data_get($finance->payload, 'flow_projection.avg_monthly_expense'),
            ] : null,
            'saved' => $saved?->payload,
            'revision' => $saved?->id ?? 0,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function managedMember(Team $team, int $memberId): User
    {
        $member = AssignableTeamUsers::forTeam($team)->firstWhere('id', $memberId);
        abort_unless($member instanceof User, 404, 'Esa persona no pertenece a este equipo.');
        abort_if(($member->membership->role ?? null) === 'client', 422, 'Ese usuario es cliente de este equipo.');

        return $member;
    }

    private function forgetTeamMembers(Request $request, Team $team): void
    {
        $team->unsetRelation('users');
        $team->unsetRelation('owner');
        $request->user()?->unsetRelation('currentTeam');
        $request->user()?->unsetRelation('teams');
    }

    public function saveDepartment(GrowhitDepartmentRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        return $team->getConnection()->transaction(function () use ($request, $team): JsonResponse
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            if ($request->filled('departmentId'))
            {
                $department = EnterpriseDepartment::query()->lockForUpdate()->findOrFail($request->integer('departmentId'));
                $this->authorize('update', $department);
            } else
            {
                $this->authorize('create', EnterpriseDepartment::class);
                $department = new EnterpriseDepartment;
            }

            if ($request->has('enabled'))
            {
                $this->departments->setEnabled($team, $department, $request->validated('enabled'));
            } else
            {
                $this->departments->save($team, $department, $request->safe()->only(['name', 'color', 'icon']));
            }
            $snapshot = $this->show($request);

            return $snapshot->setData(['departmentId' => $department->id] + $snapshot->getOriginalContent());
        });
    }

    /** @param  list<int>  $projectBoardIds */
    private function visibleTasks(Team $team, array $projectBoardIds): Builder
    {
        $boards = TaskBoard::query()->where('team_id', $team->id)
            ->where(function (Builder $query) use ($projectBoardIds): void
            {
                $query->whereIn('id', $projectBoardIds)
                    ->orWhereDoesntHave('project', fn (Builder $project): Builder => $project->withoutGlobalScope('ownership'));
            });

        return Task::query()->where('team_id', $team->id)
            ->where(function (Builder $query) use ($boards): void
            {
                $query->whereNull('board_id')->orWhereIn('board_id', $boards->select('id'));
            });
    }

    public function updateTaskStatus(UpdateGrowhitTaskStatusRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        return $team->getConnection()->transaction(function () use ($request, $user, $team, $id): JsonResponse
        {
            $boards = ProjectPolicy::getQueryFilter($user)(Project::query())->whereNotNull('board_id')->pluck('board_id');
            $task = $this->visibleTasks($team, $boards->all())->lockForUpdate()->findOrFail($id);
            abort_unless($task->canChangeStatus($user), 403);
            abort_unless((int) $task->status_id === $request->integer('previousStatusId'), 409);
            $status = TaskStatus::query()->findOrFail($request->integer('statusId'));
            $task->update(['status_id' => $status->id]);
            if (strcasecmp((string) $status->name, 'DONE') === 0)
            {
                app(GameExperienceService::class)->award(
                    (int) $team->id,
                    (int) $user->id,
                    'task_completed',
                    'task:'.$task->id,
                );
            }

            return response()->json([
                'id' => $task->id,
                'statusId' => $status->id,
                'status' => $status->name,
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    public function update(SaveGrowhitSimulationRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = EnsureGrowhitWorkspace::activeTeam($user);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        return $team->getConnection()->transaction(function () use ($request, $team, $user): JsonResponse
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $current = $this->savedGame($team, $user);
            abort_unless($request->integer('revision') === (int) $current?->id, 409);
            $save = $this->snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_SIMULATION, $request->validated('company'), 'player:'.$user->id);
            $this->snapshots->prune($team->id, TeamSnapshot::TYPE_GROWHIT_SIMULATION, 'player:'.$user->id, 3);

            return response()->json(['revision' => $save->id]);
        });
    }

    public function member(Request $request): JsonResponse
    {
        $user = $request->user();
        $team = AssignableTeamUsers::playableTeamFor($user);
        abort_unless($team instanceof Team, 403);
        $projects = ProjectPolicy::getQueryFilter($user)(Project::query())->where('team_id', $team->id);
        if ($user->roleOnTeam($team) === 'collaborator')
        {
            Project::constrainCollaboratorVisibility($projects, $user);
        }
        $boards = $projects->whereNotNull('board_id')->pluck('board_id');
        $tasks = $this->visibleTasks($team, $boards->all())->where('responsible_id', $user->id)
            ->with('status:id,name')->orderBy('due_date')->orderBy('id')
            ->get(['id', 'title', 'status_id', 'due_date', 'estimated_hours']);
        $departments = $this->departments->catalog($team);
        $positions = EnterpriseOrganization::query()->where('team_id', $team->id)->where('responsible_id', $user->id)
            ->whereIn('department_id', $departments->keys())
            ->orderBy('order')->get(['id', 'name', 'department_id']);

        return response()->json([
            'team' => $team->only('id', 'name'), 'userId' => $user->id,
            'positions' => $positions->map(fn (EnterpriseOrganization $position): array => [
                'id' => $position->id, 'name' => $position->name, 'department' => $departments->get($position->department_id)['name'] ?? null,
            ]),
            'tasks' => $tasks->map(fn (Task $task): array => [
                'id' => $task->id, 'title' => $task->title, 'status' => $task->status?->name,
                'due' => $task->due_date?->toDateString(), 'hours' => (float) $task->estimated_hours,
            ]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function chat(GrowhitChatRequest $request): JsonResponse
    {
        $user = $request->user();
        $team = AssignableTeamUsers::playableTeamFor($user);
        abort_unless($team instanceof Team, 403);
        abort_unless($request->integer('teamId') === (int) $team->id && $request->integer('userId') === (int) $user->id, 409);

        $players = AssignableTeamUsers::forTeam($team)->keyBy('id');
        abort_unless($players->has($user->id), 403);
        $players->forget($user->id);
        $peerId = $request->integer('peerId');
        abort_if($peerId && ! $players->has($peerId), 403);
        $keys = $players->map(fn (User $peer): string => min($peer->id, $user->id).':'.max($peer->id, $user->id));

        if ($request->isMethod('POST') || $request->isMethod('PATCH'))
        {
            $this->updateThread($request, $team, $keys->get($peerId));

            return response()->json(['success' => true])->header('Cache-Control', 'private, no-store');
        }

        $threads = TeamSnapshot::query()->forTeam($team->id)->ofType(TeamSnapshot::TYPE_GROWHIT_CHAT)
            ->whereIn('key', $keys->values())->get(['key', 'payload'])->keyBy('key');
        $contacts = $players->map(function (User $peer) use ($threads, $keys): array
        {
            $messages = $threads->get($keys->get($peer->id))?->payload['messages'] ?? [];

            return [
                'id' => $peer->id,
                'name' => $peer->name,
                'last' => last($messages) ?: null,
                'unread' => count(array_filter($messages, fn (array $row): bool => $row['senderId'] === $peer->id && ! $row['read'])),
            ];
        });

        return response()->json([
            'contacts' => $contacts->values(),
            'messages' => $peerId ? ($threads->get($keys->get($peerId))?->payload['messages'] ?? []) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function updateThread(GrowhitChatRequest $request, Team $team, string $key): void
    {
        $team->getConnection()->transaction(function () use ($request, $team, $key): void
        {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $thread = $this->snapshots->latest($team->id, TeamSnapshot::TYPE_GROWHIT_CHAT, $key);
            $messages = $thread?->payload['messages'] ?? [];
            if ($request->isMethod('POST'))
            {
                $messages[] = [
                    'id' => (last($messages)['id'] ?? 0) + 1,
                    'senderId' => $request->user()->id,
                    'text' => $request->validated('text'),
                    'at' => now()->toISOString(),
                    'read' => false,
                ];
                $messages = array_slice($messages, -100);
            } else
            {
                abort_unless($thread, 404);
                foreach ($messages as $index => $message)
                {
                    if ($message['senderId'] === $request->integer('peerId') && $message['id'] <= $request->integer('through'))
                    {
                        $messages[$index]['read'] = true;
                    }
                }
            }

            if ($thread)
            {
                $thread->update(['payload' => ['messages' => $messages], 'captured_at' => now()]);
            } else
            {
                $this->snapshots->store($team->id, TeamSnapshot::TYPE_GROWHIT_CHAT, ['messages' => $messages], $key);
            }
        });
    }

    /** @return Builder<Contact> */
    private function teamLeads(Team $team): Builder
    {
        return Contact::query()->withoutGlobalScope('ownership')->where('team_id', $team->id)
            ->whereHas('status', fn (Builder $status): Builder => $status->where('name', 'Lead'));
    }

    /** @return Builder<List60> */
    private function teamFollowUps(Team $team): Builder
    {
        return List60::query()->whereHas(
            'contact',
            fn (Builder $contact): Builder => $contact->withoutGlobalScope('ownership')->where('team_id', $team->id),
        );
    }

    /** @return Builder<Project> */
    private function teamProjects(Team $team): Builder
    {
        return Project::query()->withoutGlobalScope('ownership')->where('team_id', $team->id);
    }

    /** @return Builder<Project> */
    private function relevantTeamProjects(Team $team): Builder
    {
        return $this->teamProjects($team)->whereNotIn('status_id', ProjectStatus::hiddenFromDefaultListStatusIds());
    }

    public function leads(Request $request): JsonResponse
    {
        $query = $this->teamLeads($request->user()->currentTeam)
            ->with([
                'currentEnterprise:id,name',
                'responsible:id,name',
                'currentSentiment.sentiment',
                'currentSentiment.intent',
            ]);

        return $this->operationPage($request, $query, ['name', 'surname'], function (Contact $lead): array
        {
            $sentiment = $lead->currentSentiment?->sentiment;
            $intent = $lead->currentSentiment?->intent;

            return [
                'id' => $lead->id,
                'display_name' => trim($lead->name.' '.$lead->surname),
                'enterprise' => $lead->currentEnterprise?->name,
                'responsible' => $lead->responsible?->name,
                'whatsapp_avatar_url' => $lead->whatsAppPhotoUrl(),
                'sentiment' => $sentiment ? [
                    'id' => $sentiment->id,
                    'name' => $sentiment->name,
                    'emoji' => $sentiment->emoji,
                ] : null,
                'intent' => $intent ? [
                    'id' => $intent->id,
                    'name' => $intent->displayName(),
                    'emoji' => $intent->emoji,
                ] : null,
            ];
        });
    }

    public function opportunities(Request $request): JsonResponse
    {
        $query = $this->teamFollowUps($request->user()->currentTeam)
            ->with([
                'contact' => fn ($contact) => $contact->withoutGlobalScope('ownership')
                    ->select('id', 'name', 'surname', 'current_enterprise_id')
                    ->with('currentEnterprise:id,name'),
                'responsible:id,name',
                'status:id,name',
            ]);
        $search = $request->string('search')->trim()->limit(120, '')->toString();
        if ($search !== '')
        {
            $query->whereHas('contact', function (Builder $contact) use ($search): void
            {
                $contact->withoutGlobalScope('ownership')->where(function (Builder $match) use ($search): void
                {
                    SearchNormalizer::applyColumnsNavbarConditions($match, ['name', 'surname'], $search);
                });
            });
        }
        $page = $query->orderBy('date_next')->orderBy('id')->paginate(min(50, max(1, $request->integer('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (List60 $entry): array => [
                'id' => $entry->id,
                'name' => trim($entry->contact?->name.' '.$entry->contact?->surname),
                'enterprise' => $entry->contact?->currentEnterprise?->name,
                'status' => $entry->status?->name,
                'date_next' => $entry->date_next?->format('Y-m-d'),
                'responsible' => $entry->responsible?->name,
                'contact_id' => $entry->contact_id,
            ])->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $query = Order::query()->where('team_id', $request->user()->currentTeam->id)
            ->with(['contact' => fn ($contact) => $contact->withoutGlobalScope('ownership')->select('id', 'name', 'surname')]);

        return $this->operationPage($request, $query, ['order_number'], fn (Order $order): array => [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'contact' => ['name' => trim($order->contact?->name.' '.$order->contact?->surname)],
            'payment_status_label' => $order->payment_status_label,
            'delivery_status_label' => $order->delivery_status_label,
            'total_amount' => (float) $order->total_amount,
        ]);
    }

    /** @param list<string> $searchColumns */
    private function operationPage(Request $request, Builder $query, array $searchColumns, callable $format): JsonResponse
    {
        $search = $request->string('search')->trim()->limit(120, '')->toString();
        if ($search !== '')
        {
            SearchNormalizer::applyColumnsNavbarConditions($query, $searchColumns, $search);
        }
        $page = $query->latest('id')->paginate(min(50, max(1, $request->integer('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map($format)->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function estimates(Request $request): JsonResponse
    {
        $user = $request->user();
        $search = $request->string('search')->trim()->limit(120, '')->toString();
        $projects = $this->relevantTeamProjects($user->currentTeam)
            ->select(['id', 'name', 'price', 'board_id', 'enterprise_id', 'responsible_id', 'status_id', 'created_at'])
            ->with([
                'client:id,name', 'status:id,name', 'responsible:id,name',
                'board' => fn ($board) => $board->select('id')->withSum('tasks', 'estimated_hours'),
            ])
            ->when($search !== '', fn (Builder $query): Builder => $query->where('name', 'like', '%'.$search.'%'))
            ->orderByDesc('id')->paginate(20);

        return response()->json([
            'team' => ['id' => $user->currentTeam->id],
            'data' => $projects->through(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'price' => $project->price,
                'hours' => (float) $project->board?->tasks_sum_estimated_hours,
                'client' => $project->client?->only('name'),
                'status' => $project->status?->only('name'),
                'responsible' => $project->responsible?->only('name'),
                'created_at' => $project->created_at?->toIso8601String(),
            ]),
        ]);
    }

    public function ads(Request $request, PaidAdCampaignApiService $campaigns): JsonResponse
    {
        $page = $campaigns->paginate(
            $request->user()->currentTeam,
            $request->string('search')->trim()->limit(120, '')->toString(),
            max(1, $request->integer('page', 1)),
            20,
        );

        return response()->json([
            'data' => $page->getCollection()->map($campaigns->formatForList(...)),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function savedGame(Team $team, User $user): ?TeamSnapshot
    {
        return $this->snapshots->latest($team->id, TeamSnapshot::TYPE_GROWHIT_SIMULATION, 'player:'.$user->id);
    }
}
