<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreTeamUserRequest;
use App\Http\Requests\Api\UpdateTeamUserPasswordRequest;
use App\Http\Requests\Api\UpdateTeamUserRequest;
use App\Models\Project;
use App\Models\Team;
use App\Models\Time;
use App\Models\User;
use App\Support\AssignableTeamUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    /**
     * List users of the authenticated user's current team (for IDONEO app).
     *
     * Query params:
     * - assignable=1: only staff via team membership pivot (admin, collaborator, editor, etc.). Excludes clients.
     * - assignees=1: team owner plus members whose team role is admin, collaborator, or employee.
     * - project_id: only the collaborators saved on that project.
     * - admins=1: team owner plus members whose team role is admin.
     * - assistant=1 / basic=1: same staff set as assignable (membership pivot, excludes clients).
     */
    public function index(Request $request): JsonResponse
    {
        $team = $this->currentTeam($request->user());
        if (! $team)
        {
            return response()->json(['success' => true, 'users' => []]);
        }

        /** @var Collection<int, User> $teamUsers */
        $teamUsers = $this->limitToProjectParticipants($team, $this->teamUsers($team, $request), $request);
        $workingIds = $request->boolean('assignees')
            ? $this->workingUserIds($team, $teamUsers)
            : [];

        return response()->json([
            'success' => true,
            'users' => $teamUsers
                ->map(fn (User $teamUser) => $this->presentUser(
                    $teamUser,
                    $team,
                    $request->boolean('assignees') ? in_array((int) $teamUser->id, $workingIds, true) : null,
                ))
                ->values(),
        ]);
    }

    public function store(StoreTeamUserRequest $request): JsonResponse
    {
        $actor = $request->user();
        $team = $this->currentTeam($actor);
        if (! $team)
        {
            return response()->json([
                'success' => false,
                'message' => __('No hay equipo actual.'),
            ], 422);
        }

        if (! $this->canManageTeamUsers($actor, $team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tenés permiso para agregar usuarios.'),
            ], 403);
        }

        $validated = $request->validated();
        $role = $validated['role'] ?? 'admin';
        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($role);
        $user->teams()->syncWithoutDetaching([$team->id => ['role' => $role]]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->load('roles');

        return response()->json([
            'success' => true,
            'user' => $this->presentUser($user, $team),
        ], 201);
    }

    public function update(UpdateTeamUserRequest $request, User $user): JsonResponse
    {
        $managed = $this->managedTeamUser($request, $user);
        if ($managed instanceof JsonResponse)
        {
            return $managed;
        }

        [, $team] = $managed;
        $validated = $request->validated();
        $isOwner = (int) $team->user_id === (int) $user->id;

        if ($this->roleOnTeam($user, $team) === 'client')
        {
            return response()->json([
                'success' => false,
                'message' => __('Ese usuario es cliente de este equipo, no un administrador.'),
            ], 422);
        }

        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ]);

        if (! empty($validated['password']))
        {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        if (! $isOwner && ! empty($validated['role']))
        {
            $role = $validated['role'];
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $user->syncRoles([$role]);
            $user->teams()->updateExistingPivot($team->id, ['role' => $role]);
        }

        $user->load('roles');

        return response()->json([
            'success' => true,
            'message' => __('Usuario actualizado.'),
            'user' => $this->presentUser($user, $team),
        ]);
    }

    public function updatePassword(UpdateTeamUserPasswordRequest $request, User $user): JsonResponse
    {
        $managed = $this->managedTeamUser($request, $user);
        if ($managed instanceof JsonResponse)
        {
            return $managed;
        }

        $user->forceFill([
            'password' => Hash::make($request->validated()['password']),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => __('Contraseña actualizada.'),
        ]);
    }

    public function sendPasswordReset(Request $request, User $user): JsonResponse
    {
        $managed = $this->managedTeamUser($request, $user);
        if ($managed instanceof JsonResponse)
        {
            return $managed;
        }

        $request->validate([
            'frontend_url' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:64', 'in:'.implode(',', \App\Support\FrontendAppBrand::allowedKeys())],
        ]);

        Password::sendResetLink(['email' => $user->email]);

        return response()->json([
            'success' => true,
            'message' => __('Enviamos un enlace para restablecer la contraseña.'),
        ]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $managed = $this->managedTeamUser($request, $user);
        if ($managed instanceof JsonResponse)
        {
            return $managed;
        }

        [$actor, $team] = $managed;

        if ((int) $user->id === (int) $actor->id)
        {
            return response()->json([
                'success' => false,
                'message' => __('No podés quitarte a vos mismo.'),
            ], 422);
        }

        if ((int) $team->user_id === (int) $user->id)
        {
            return response()->json([
                'success' => false,
                'message' => __('No se puede quitar al dueño del equipo.'),
            ], 422);
        }

        if ($this->roleOnTeam($user, $team) === 'client')
        {
            return response()->json([
                'success' => false,
                'message' => __('Ese usuario es cliente de este equipo.'),
            ], 422);
        }

        $user->teams()->detach($team->id);

        if ((int) $user->current_team_id === (int) $team->id)
        {
            $nextTeamId = $user->teams()->value('teams.id');
            $user->forceFill(['current_team_id' => $nextTeamId])->save();
        }

        return response()->json([
            'success' => true,
            'message' => __('Usuario quitado del equipo.'),
        ]);
    }

    private function currentTeam(?User $user): ?Team
    {
        if (! $user)
        {
            return null;
        }

        $user->loadMissing('currentTeam');

        return $user->currentTeam ?? $user->teams()->first();
    }

    private function canManageTeamUsers(User $actor, Team $team): bool
    {
        return $actor->canManageTeam($team);
    }

    /**
     * @return array{0: User, 1: Team}|JsonResponse
     */
    private function managedTeamUser(Request $request, User $user): array|JsonResponse
    {
        $actor = $request->user();
        $team = $this->currentTeam($actor);
        if (! $actor || ! $team)
        {
            return response()->json([
                'success' => false,
                'message' => __('No hay equipo actual.'),
            ], 422);
        }

        if (! $this->canManageTeamUsers($actor, $team))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tenés permiso para gestionar usuarios.'),
            ], 403);
        }

        if (! $team->allUsers()->contains('id', $user->id))
        {
            return response()->json([
                'success' => false,
                'message' => __('Ese usuario no pertenece a este equipo.'),
            ], 404);
        }

        return [$actor, $team];
    }

    /**
     * @return Collection<int, User>
     */
    private function teamUsers(Team $team, Request $request): Collection
    {
        $actor = $request->user();
        if ($actor instanceof User && $actor->actsAsClientOnTeam($team))
        {
            return collect([$actor->loadMissing('roles')]);
        }

        if ($request->boolean('assignable'))
        {
            return AssignableTeamUsers::forTeam($team);
        }

        if ($request->boolean('assignees'))
        {
            return $this->assignees($team);
        }

        if ($request->boolean('assistant') || $request->boolean('basic'))
        {
            return AssignableTeamUsers::forTeam($team);
        }

        if (! $request->boolean('admins'))
        {
            return $team->allUsers()->load('roles')->sortBy('name')->values();
        }

        $ownerId = (int) $team->user_id;

        return $team->allUsers()
            ->load('roles')
            ->filter(function (User $teamUser) use ($ownerId)
            {
                if ($ownerId > 0 && (int) $teamUser->id === $ownerId)
                {
                    return true;
                }

                return ($teamUser->membership->role ?? null) === 'admin';
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * A project limits task assignees to the collaborators saved on it.
     *
     * @param  Collection<int, User>  $teamUsers
     * @return Collection<int, User>
     */
    private function limitToProjectParticipants(Team $team, Collection $teamUsers, Request $request): Collection
    {
        if (! $request->filled('project_id'))
        {
            return $teamUsers;
        }

        $project = Project::query()
            ->where('team_id', $team->id)
            ->find($request->integer('project_id'));

        if (! $project)
        {
            return $teamUsers;
        }

        $allowed = $project->participants()->pluck('users.id')->map(fn ($id) => (int) $id)->all();

        return AssignableTeamUsers::forTeam($team)
            ->filter(fn (User $teamUser) => in_array((int) $teamUser->id, $allowed, true))
            ->values();
    }

    /**
     * Team owner plus members whose team role is admin, collaborator, or employee.
     *
     * @return Collection<int, User>
     */
    private function assignees(Team $team): Collection
    {
        $ownerId = (int) $team->user_id;

        return $team->allUsers()
            ->load('roles')
            ->filter(function (User $teamUser) use ($ownerId)
            {
                if ($ownerId > 0 && (int) $teamUser->id === $ownerId)
                {
                    return true;
                }

                $role = $teamUser->membership->role ?? null;

                return in_array($role, ['admin', 'collaborator', 'employee'], true);
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<int>
     */
    private function workingUserIds(Team $team, Collection $users): array
    {
        $ids = $users->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === [])
        {
            return [];
        }

        return Time::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->whereIn('user_id', $ids)
            ->whereNull('end_time')
            ->whereNotNull('start_time')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, name: string, email: string, role: ?string, roles: list<string>, is_owner: bool, working?: bool}
     */
    /**
     * Role of this user on the given team. A global Spatie role belongs to
     * whatever workspace granted it and must not be reported as this team's role.
     */
    private function roleOnTeam(User $user, Team $team): ?string
    {
        $membership = $user->membership ?? null;
        $role = is_object($membership) ? ($membership->role ?? null) : null;

        if (is_string($role) && $role !== '')
        {
            return $role;
        }

        $attached = $user->relationLoaded('teams')
            ? $user->teams->firstWhere('id', $team->id)
            : $user->teams()->where('teams.id', $team->id)->first();
        $attachedRole = $attached?->pivot->role ?? null;

        return is_string($attachedRole) && $attachedRole !== '' ? $attachedRole : null;
    }

    private function presentUser(User $user, Team $team, ?bool $working = null): array
    {
        $isOwner = (int) $team->user_id === (int) $user->id;
        $membershipRole = $this->roleOnTeam($user, $team);
        if ($isOwner && ($membershipRole === null || $membershipRole === ''))
        {
            $membershipRole = 'owner';
        }

        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $membershipRole,
            'roles' => is_string($membershipRole) && $membershipRole !== '' ? [$membershipRole] : [],
            'is_owner' => $isOwner,
        ];

        if ($working !== null)
        {
            $payload['working'] = $working;
        }

        return $payload;
    }
}
