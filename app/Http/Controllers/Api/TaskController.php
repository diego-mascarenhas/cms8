<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendTaskCommunication;
use App\Mail\ClientChangeRequestMail;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskCommunication;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\Time;
use App\Models\User;
use App\Services\CursorCloudAgentService;
use App\Services\GameExperienceService;
use App\Support\TaskImageOptimizer;
use App\Support\TaskTimeBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class TaskController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next)
        {
            $user = $request->user();
            if ($user?->actsAsClientOnTeam($user->currentTeam) && $request->is('api/tasks', 'api/tasks/*'))
            {
                abort(403);
            }

            return $next($request);
        });
    }

    /**
     * Obtiene la lista de estados disponibles para las tareas.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function statuses()
    {
        $statuses = TaskStatus::orderBy('order')
            ->get()
            ->map(function ($status)
            {
                return [
                    'id' => $status->id,
                    'name' => $status->name,
                    'translated_name' => $status->translated_name,
                    'color' => $status->color,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $statuses,
        ]);
    }

    /**
     * Lista todas las tareas asociadas a un proyecto por project_key (sin autenticación).
     * Para integración externa (ej. Oba) igual que time/store-by-project-key.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function tasksByProjectKey(Request $request)
    {
        $validated = $request->validate([
            'project_key' => 'required|string|size:64',
        ]);

        $project = Project::findByKey($validated['project_key']);
        if (! $project)
        {
            return response()->json([
                'success' => false,
                'message' => __('Proyecto no encontrado con la clave indicada.'),
            ], 404);
        }

        if (! $project->board_id)
        {
            return response()->json([
                'success' => true,
                'data' => [],
                'total' => 0,
                'project' => [
                    'id' => $project->id,
                    'name' => $project->name,
                ],
            ]);
        }

        $tasks = Task::withoutGlobalScopes()
            ->where('board_id', $project->board_id)
            ->with(['status', 'category', 'responsible'])
            ->defaultOrder()
            ->get();

        $data = $tasks->map(function ($task)
        {
            return [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'start_date' => $task->start_date?->format('Y-m-d'),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'estimated_hours' => $task->estimated_hours,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'category' => [
                    'id' => $task->category?->id,
                    'name' => $task->category?->name,
                ],
                'responsible' => [
                    'id' => $task->responsible?->id,
                    'name' => $task->responsible?->name,
                    'email' => $task->responsible?->email,
                ],
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'total' => $data->count(),
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
            ],
        ]);
    }

    /**
     * Lista tareas por context_key (proyecto + usuario). Con una sola clave puedes listar y luego asignar.
     * Misma respuesta que tasks-by-project-key.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function tasksByContextKey(Request $request)
    {
        $validated = $request->validate([
            'context_key' => 'required|string',
        ]);

        $decoded = Project::decodeContextKey($validated['context_key']);
        if (! $decoded)
        {
            return response()->json([
                'success' => false,
                'message' => __('Clave de contexto inválida o corrupta.'),
            ], 422);
        }

        $project = Project::findByKey($decoded['project_key']);
        if (! $project)
        {
            return response()->json([
                'success' => false,
                'message' => __('Proyecto no encontrado con la clave indicada.'),
            ], 404);
        }

        if (! $project->board_id)
        {
            return response()->json([
                'success' => true,
                'data' => [],
                'total' => 0,
                'project' => [
                    'id' => $project->id,
                    'name' => $project->name,
                ],
            ]);
        }

        $tasks = Task::withoutGlobalScopes()
            ->where('board_id', $project->board_id)
            ->with(['status', 'category', 'responsible'])
            ->defaultOrder()
            ->get();

        $data = $tasks->map(function ($task)
        {
            return [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'start_date' => $task->start_date?->format('Y-m-d'),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'estimated_hours' => $task->estimated_hours,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'category' => [
                    'id' => $task->category?->id,
                    'name' => $task->category?->name,
                ],
                'responsible' => [
                    'id' => $task->responsible?->id,
                    'name' => $task->responsible?->name,
                    'email' => $task->responsible?->email,
                ],
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'total' => $data->count(),
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
            ],
        ]);
    }

    /**
     * Asigna la tarea al usuario indicado en la context_key y pone la tarea en estado "En progreso".
     * La context_key contiene proyecto + usuario (generada en la ficha del proyecto como "Clave MCP").
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function taskAssignAndStart(Request $request)
    {
        $validated = $request->validate([
            'context_key' => 'required|string',
            'task_id' => 'required|integer|min:1',
        ]);

        $decoded = Project::decodeContextKey($validated['context_key']);
        if (! $decoded)
        {
            return response()->json([
                'success' => false,
                'message' => __('Clave de contexto inválida o corrupta.'),
            ], 422);
        }

        $project = Project::findByKey($decoded['project_key']);
        if (! $project || ! $project->board_id)
        {
            return response()->json([
                'success' => false,
                'message' => __('Proyecto no encontrado o sin tablero.'),
            ], 404);
        }

        $user = \App\Models\User::withoutGlobalScopes()->find($decoded['user_id']);
        if (! $user)
        {
            return response()->json([
                'success' => false,
                'message' => __('Usuario no encontrado.'),
            ], 404);
        }

        $isMember = $user->teams()->where('team_id', $project->team_id)->exists();
        if (! $isMember)
        {
            return response()->json([
                'success' => false,
                'message' => __('El usuario no pertenece al equipo del proyecto.'),
            ], 403);
        }

        $inProgressStatus = TaskStatus::where('name', 'IN_PROGRESS')->first();
        if (! $inProgressStatus)
        {
            return response()->json([
                'success' => false,
                'message' => __('Estado "En progreso" no configurado.'),
            ], 500);
        }

        $task = Task::withoutGlobalScopes()
            ->where('id', $validated['task_id'])
            ->where('board_id', $project->board_id)
            ->first();

        if (! $task)
        {
            return response()->json([
                'success' => false,
                'message' => __('Tarea no encontrada o no pertenece a este proyecto.'),
            ], 404);
        }

        $task->update([
            'responsible_id' => $user->id,
            'status_id' => $inProgressStatus->id,
        ]);

        // Stop any other running timer for this user (except this task) and persist duration
        Time::withoutGlobalScope('team')
            ->where('user_id', $user->id)
            ->where('task_id', '!=', $task->id)
            ->whereNull('end_time')
            ->get()
            ->each(function (Time $t)
            {
                $t->update(['end_time' => now()]);
                $t->calculateDuration();
            });

        // Create time entry so start/end can be computed when task is completed (only if none running for this task)
        $existingRunning = Time::withoutGlobalScope('team')
            ->where('task_id', $task->id)
            ->where('user_id', $user->id)
            ->whereNull('end_time')
            ->exists();

        if (! $existingRunning)
        {
            Time::withoutGlobalScope('team')->create([
                'team_id' => $task->team_id,
                'user_id' => $user->id,
                'task_id' => $task->id,
                'start_time' => now(),
                'description' => $task->title,
                'is_billable' => true,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => __('Tarea asignada y puesta en progreso.'),
            'task' => [
                'id' => $task->id,
                'title' => $task->title,
                'responsible' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'status' => [
                    'id' => $inProgressStatus->id,
                    'name' => $inProgressStatus->name,
                ],
            ],
        ]);
    }

    /**
     * Marca la tarea como finalizada (DONE) usando context_key (proyecto + usuario).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function taskCompleteByContextKey(Request $request)
    {
        $validated = $request->validate([
            'context_key' => 'required|string',
            'task_id' => 'required|integer|min:1',
        ]);

        $decoded = Project::decodeContextKey($validated['context_key']);
        if (! $decoded)
        {
            return response()->json([
                'success' => false,
                'message' => __('Clave de contexto inválida o corrupta.'),
            ], 422);
        }

        $project = Project::findByKey($decoded['project_key']);
        if (! $project || ! $project->board_id)
        {
            return response()->json([
                'success' => false,
                'message' => __('Proyecto no encontrado o sin tablero.'),
            ], 404);
        }

        $user = \App\Models\User::withoutGlobalScopes()->find($decoded['user_id']);
        if (! $user)
        {
            return response()->json([
                'success' => false,
                'message' => __('Usuario no encontrado.'),
            ], 404);
        }

        $isMember = $user->teams()->where('team_id', $project->team_id)->exists();
        if (! $isMember)
        {
            return response()->json([
                'success' => false,
                'message' => __('El usuario no pertenece al equipo del proyecto.'),
            ], 403);
        }

        $doneStatus = TaskStatus::where('name', 'DONE')->first();
        if (! $doneStatus)
        {
            return response()->json([
                'success' => false,
                'message' => __('Estado "Completado" no configurado.'),
            ], 500);
        }

        $task = Task::withoutGlobalScopes()
            ->where('id', $validated['task_id'])
            ->where('board_id', $project->board_id)
            ->first();

        if (! $task)
        {
            return response()->json([
                'success' => false,
                'message' => __('Tarea no encontrada o no pertenece a este proyecto.'),
            ], 404);
        }

        $task->update(['status_id' => $doneStatus->id]);
        app(GameExperienceService::class)->award(
            (int) $project->team_id,
            (int) $user->id,
            'task_completed',
            'task:'.$task->id,
        );

        // Close running time entry for this task and user so actual hours are computed
        $runningTime = Time::withoutGlobalScope('team')
            ->where('task_id', $task->id)
            ->where('user_id', $user->id)
            ->whereNull('end_time')
            ->first();

        if ($runningTime)
        {
            $runningTime->update(['end_time' => now()]);
            $runningTime->calculateDuration();
        }

        return response()->json([
            'success' => true,
            'message' => __('Tarea marcada como finalizada.'),
            'task' => [
                'id' => $task->id,
                'title' => $task->title,
                'status' => [
                    'id' => $doneStatus->id,
                    'name' => $doneStatus->name,
                ],
            ],
        ]);
    }

    /**
     * Counts of pending tasks for the current team: all vs assigned to the user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function summary(Request $request)
    {
        $user = $request->user();

        $pendingQuery = Task::query()->whereHas('status', function ($query)
        {
            $query->whereNotIn('name', ['DONE', 'CANCELLED']);
        });

        if ($this->collaboratorSeesProjectTasks($user))
        {
            $pendingQuery->whereIn('board_id', $this->collaboratorBoardIds($user));
        }

        $total = (clone $pendingQuery)->count();
        $mine = (clone $pendingQuery)->where('responsible_id', $user->id)->count();

        return response()->json([
            'success' => true,
            'data' => [
                'total' => $total,
                'mine' => $mine,
            ],
        ]);
    }

    /**
     * Lista las tareas asignadas al usuario autenticado.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Query base: tareas asignadas al usuario (admins can filter by board/project without own-only)
        $query = Task::with(['status', 'category', 'project', 'responsible', 'media'])->withCount('media');

        $seeEveryTask = $request->boolean('all') && $user->hasAnyRole(['admin', 'root']);
        $seeProjectTasks = $request->boolean('all') && $this->collaboratorSeesProjectTasks($user);

        if ($seeProjectTasks)
        {
            $query->whereIn('board_id', $this->collaboratorBoardIds($user))
                ->whereHas('status', function ($status)
                {
                    $status->whereIn('name', ['TO_DO', 'IN_PROGRESS', 'REVIEW']);
                });
        } elseif (! $seeEveryTask && (! $user->hasRole('admin') || (! $request->filled('board_id') && ! $request->filled('project_id'))))
        {
            $query->where('responsible_id', $user->id);
        }

        // Filtros opcionales
        if ($request->has('status_id'))
        {
            $query->where('status_id', $request->status_id);
        }

        if ($request->filled('board_id'))
        {
            $query->where('board_id', $request->integer('board_id'));
        }

        if ($request->filled('project_id'))
        {
            $project = Project::find($request->integer('project_id'));
            if ($project?->board_id)
            {
                $query->where('board_id', $project->board_id);
            } else
            {
                $query->whereRaw('1 = 0');
            }
        }

        if ($request->has('pending_only') && $request->pending_only)
        {
            $query->whereHas('status', function ($q)
            {
                $q->whereNotIn('name', ['DONE', 'CANCELLED']);
            });
        }

        // Ordenamiento
        $tasks = $query->defaultOrder()->get();
        $notesByTask = TaskCommunication::query()
            ->with('user')
            ->whereIn('task_id', $tasks->pluck('id'))
            ->orderBy('created_at')
            ->get()
            ->groupBy('task_id');
        $timesByTask = Time::query()
            ->with('user')
            ->whereIn('task_id', $tasks->pluck('id'))
            ->get()
            ->groupBy('task_id');

        // Transformar a formato API
        $data = $tasks->map(function ($task) use ($user, $timesByTask, $notesByTask)
        {
            $taskTimes = $timesByTask->get($task->id, collect());
            $activeTime = $taskTimes->first(function (Time $time) use ($user)
            {
                return (int) $time->user_id === (int) $user->id && $time->end_time === null;
            });
            $cover = $task->media->first(function ($media)
            {
                return str_starts_with((string) $media->mime_type, 'image/');
            });

            return [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'start_date' => $task->start_date?->format('Y-m-d'),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'estimated_hours' => $task->estimated_hours,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'category' => [
                    'id' => $task->category?->id,
                    'name' => $task->category?->name,
                ],
                'project' => $task->project ? [
                    'id' => $task->project->id,
                    'name' => $task->project->name,
                ] : null,
                'responsible' => [
                    'id' => $task->responsible?->id,
                    'name' => $task->responsible?->name,
                    'email' => $task->responsible?->email,
                    'profile_photo_url' => $task->responsible?->profile_photo_url,
                ],
                'attachments_count' => (int) $task->media_count,
                'cover_url' => $cover?->getUrl() ?: null,
                'time_seconds' => $this->loggedSeconds($taskTimes),
                'running_timers' => $taskTimes
                    ->filter(fn (Time $time) => $time->end_time === null && $time->start_time)
                    ->count(),
                'workers' => \App\Support\TaskTimeBudget::workers($taskTimes),
                'notes' => $notesByTask->get($task->id, collect())->map(function (TaskCommunication $note)
                {
                    return [
                        'id' => $note->id,
                        'subject' => $note->subject,
                        'message' => $note->message,
                        'response' => $note->response,
                        'sender_name' => $note->user?->name ?? 'Cliente',
                        'created_at' => $note->created_at?->toIso8601String(),
                    ];
                })->values()->all(),
                'active_time' => $activeTime ? [
                    'id' => $activeTime->id,
                    'started_at' => $activeTime->start_time->toIso8601String(),
                    'elapsed_seconds' => $activeTime->start_time->diffInSeconds(now()),
                ] : null,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'total' => $data->count(),
        ]);
    }

    /**
     * Muestra el detalle de una tarea específica.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Request $request, $id)
    {
        $task = Task::with(['status', 'category', 'project', 'responsible'])
            ->findOrFail($id);

        // Validar que el usuario tenga acceso a esta tarea
        // (El global scope ya filtra por team_id, pero verificamos responsible)
        if ($task->responsible_id !== $request->user()->id && ! $request->user()->hasRole('admin'))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para ver esta tarea.'),
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'start_date' => $task->start_date?->format('Y-m-d'),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'estimated_hours' => $task->estimated_hours,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'category' => [
                    'id' => $task->category?->id,
                    'name' => $task->category?->name,
                ],
                'project' => $task->project ? [
                    'id' => $task->project->id,
                    'name' => $task->project->name,
                ] : null,
                'responsible' => [
                    'id' => $task->responsible?->id,
                    'name' => $task->responsible?->name,
                    'email' => $task->responsible?->email,
                ],
                'board' => $task->board ? [
                    'id' => $task->board->id,
                    'name' => $task->board->name,
                ] : null,
            ],
        ]);
    }

    /**
     * Crea una nueva tarea y opcionalmente inicia el timer.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_timer' => 'nullable|boolean',
            'board_id' => 'nullable|integer|exists:task_boards,id',
            'project_id' => 'nullable|integer|exists:projects,id',
            'status_id' => 'nullable|integer|exists:task_statuses,id',
            'responsible_id' => 'nullable|integer|exists:users,id',
            'estimated_hours' => 'nullable|numeric|min:0',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'attachment' => 'nullable|file|image|max:10240',
            'keep_original' => 'nullable|boolean',
        ]);

        $user = $request->user();

        $project = null;
        $boardId = $validated['board_id'] ?? null;
        if (! empty($validated['project_id']))
        {
            $project = Project::query()
                ->withoutGlobalScope('team')
                ->withoutGlobalScope('ownership')
                ->find($validated['project_id']);
            if ($project && $user->can('view', $project) && ! $boardId)
            {
                $boardId = $project->board_id;
            }
        } elseif ($boardId)
        {
            $project = Project::where('board_id', $boardId)->first();
        }

        $creatingAsClient = $project && $project->viewedAsClient($user);
        if (! $creatingAsClient && $user->hasRole('client') && ! $user->hasAnyRole(['admin', 'root', 'collaborator', 'developer', 'editor', 'technical']))
        {
            return response()->json([
                'success' => false,
                'message' => __('No puedes crear tareas en este proyecto.'),
            ], 403);
        }

        $dueDate = $validated['due_date'] ?? now()->addDays(7)->toDateString();
        $projectEnd = $project?->date_end?->format('Y-m-d');
        if ($this->dueDateIsAfterProjectEnd($dueDate, $projectEnd))
        {
            if (array_key_exists('due_date', $validated) && $validated['due_date'])
            {
                return response()->json([
                    'success' => false,
                    'message' => __('La fecha de entrega no puede ser posterior a la del proyecto.'),
                ], 422);
            }

            $dueDate = $projectEnd;
        }

        // Obtener el estado inicial (TO_DO por defecto, o IN_PROGRESS si se inicia el timer)
        $defaultStatus = TaskStatus::where('name', ($validated['start_timer'] ?? false) && ! $creatingAsClient ? 'IN_PROGRESS' : 'TO_DO')->first();
        $statusId = $creatingAsClient
            ? ($defaultStatus?->id ?? 1)
            : ($validated['status_id'] ?? ($defaultStatus?->id ?? 1));

        $nextOrder = $boardId
            ? ((int) Task::where('board_id', $boardId)->max('order') + 1)
            : 0;

        // Crear la tarea
        $task = Task::create([
            'board_id' => $boardId,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'responsible_id' => $creatingAsClient
                ? ($project->responsible_id ?: $user->id)
                : ($validated['responsible_id'] ?? $user->id),
            'status_id' => $statusId,
            'estimated_hours' => $creatingAsClient ? null : ($validated['estimated_hours'] ?? 1),
            'order' => $nextOrder,
            'start_date' => $validated['start_date'] ?? now()->toDateString(),
            'due_date' => $dueDate,
            'team_id' => $creatingAsClient ? $project->team_id : $user->currentTeam->id,
        ]);

        if ($creatingAsClient)
        {
            $this->storeClientImage($task, $request, false);
        } elseif ($request->hasFile('attachment'))
        {
            $task->addMediaFromRequest('attachment')->toMediaCollection('attachments');
        }

        // Si se solicita, iniciar el timer automáticamente
        $timeId = null;
        if (($validated['start_timer'] ?? false) && ! $creatingAsClient)
        {
            // Stop any other running timer and persist duration
            Time::where('user_id', $user->id)
                ->whereNull('end_time')
                ->get()
                ->each(function (Time $t)
                {
                    $t->update(['end_time' => now()]);
                    $t->calculateDuration();
                });

            // Crear registro de tiempo
            $time = Time::create([
                'task_id' => $task->id,
                'user_id' => $user->id,
                'team_id' => $user->currentTeam->id,
                'start_time' => now(),
            ]);

            $timeId = $time->id;
        }

        $task->load('status');

        return response()->json([
            'success' => true,
            'message' => __('Tarea creada correctamente.'),
            'data' => [
                'task_id' => $task->id,
                'title' => $task->title,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'time_id' => $timeId,
                'timer_started' => $validated['start_timer'] ?? false,
            ],
        ], 201);
    }

    /**
     * Inicia el registro de tiempo para una tarea.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function start(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        if (! $this->userMayTrackTime($request->user()))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para iniciar esta tarea.'),
            ], 403);
        }

        $logger = $this->resolveTimeLogger($request, $task);

        if ($logger instanceof JsonResponse)
        {
            return $logger;
        }

        TaskTimeBudget::cap($task);

        $remaining = TaskTimeBudget::remainingSeconds($task);

        if ($remaining !== null && $remaining <= 0)
        {
            return response()->json([
                'success' => false,
                'message' => __('La tarea ya alcanzó el tiempo estimado.'),
            ], 422);
        }

        $activeTime = $this->openTimer($task, $logger->id);

        if ($activeTime)
        {
            $this->moveTaskToInProgress($task);

            return response()->json([
                'success' => true,
                'message' => __('El timer ya está corriendo para esta tarea.'),
                'data' => $this->timerPayload($task, $activeTime),
            ]);
        }

        Time::withoutGlobalScope('team')
            ->where('user_id', $logger->id)
            ->where('task_id', '!=', $task->id)
            ->whereNull('end_time')
            ->get()
            ->each(function (Time $time)
            {
                $time->update(['end_time' => now()]);
                $time->calculateDuration();
            });

        $time = Time::create([
            'task_id' => $task->id,
            'user_id' => $logger->id,
            'team_id' => $task->team_id,
            'start_time' => now(),
        ]);

        $this->moveTaskToInProgress($task);

        return response()->json([
            'success' => true,
            'message' => __('Tarea iniciada correctamente.'),
            'data' => $this->timerPayload($task, $time),
        ], 201);
    }

    /**
     * Detiene el registro de tiempo activo para una tarea.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function stop(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        if (! $this->userMayTrackTime($request->user()))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para detener esta tarea.'),
            ], 403);
        }

        $logger = $this->resolveTimeLogger($request, $task);

        if ($logger instanceof JsonResponse)
        {
            return $logger;
        }

        $activeTime = $this->openTimer($task, $logger->id);

        if (! $activeTime)
        {
            return response()->json([
                'success' => false,
                'message' => __('No hay un registro de tiempo activo para esta tarea.'),
            ], 400);
        }

        $exhaustion = TaskTimeBudget::exhaustionAt($task);

        if ($exhaustion && $exhaustion->lessThanOrEqualTo(now()))
        {
            TaskTimeBudget::cap($task);
            $activeTime->refresh();
        } else
        {
            $activeTime->update(['end_time' => now()]);
            $activeTime->calculateDuration();
        }

        $duration = (int) $activeTime->duration_seconds;

        $task->load('status');

        return response()->json([
            'success' => true,
            'message' => __('Tarea detenida correctamente.'),
            'data' => [
                'time_id' => $activeTime->id,
                'task_id' => $task->id,
                'user_id' => $activeTime->user_id,
                'started_at' => $activeTime->start_time->toIso8601String(),
                'ended_at' => $activeTime->end_time->toIso8601String(),
                'duration_seconds' => $duration,
                'duration_formatted' => gmdate('H:i:s', $duration),
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
            ],
        ]);
    }

    private function userMayTrackTime(User $user): bool
    {
        if ($user->hasAnyRole(['admin', 'root', 'collaborator', 'employee', 'developer', 'technical', 'editor']))
        {
            return true;
        }

        return ! $user->hasRole('client');
    }

    private function collaboratorSeesProjectTasks(User $user): bool
    {
        return $user->hasRole('collaborator') && ! $user->hasAnyRole(['admin', 'root']);
    }

    /**
     * Boards of the projects this collaborator participates in.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function collaboratorBoardIds(User $user): Collection
    {
        return Project::query()
            ->whereNotNull('board_id')
            ->whereHas('participants', function ($participants) use ($user)
            {
                $participants->where('users.id', $user->id);
            })
            ->pluck('board_id');
    }

    private function moveTaskToInProgress(Task $task): void
    {
        $inProgressStatus = TaskStatus::where('name', 'IN_PROGRESS')->first();
        if ($inProgressStatus && $task->status_id !== $inProgressStatus->id)
        {
            $task->update(['status_id' => $inProgressStatus->id]);
        }

        $task->load('status');
    }

    /**
     * @return array<string, mixed>
     */
    private function timerPayload(Task $task, Time $time): array
    {
        $time->loadMissing('user');
        $stopsAt = TaskTimeBudget::exhaustionAt($task);

        return [
            'time_id' => $time->id,
            'task_id' => $task->id,
            'user_id' => $time->user_id,
            'user_name' => $time->user?->name,
            'started_at' => $time->start_time->toIso8601String(),
            'stops_at' => $stopsAt?->toIso8601String(),
            'status' => [
                'id' => $task->status?->id,
                'name' => $task->status?->name,
                'translated_name' => $task->status?->translated_name,
            ],
        ];
    }

    private function resolveTimeLogger(Request $request, Task $task): User|JsonResponse
    {
        $actor = $request->user();
        $requestedId = (int) $request->input('user_id', 0);

        if ($requestedId <= 0 || $requestedId === (int) $actor->id)
        {
            return $actor;
        }

        if (! $actor->hasRole(['admin', 'root']))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para contabilizar horas de otro usuario.'),
            ], 403);
        }

        $team = Team::query()->find($task->team_id);
        $logger = $team?->allUsers()->first(fn (User $member): bool => (int) $member->id === $requestedId);

        if (! $logger || ! $this->memberCanLogTime($team, $logger))
        {
            return response()->json([
                'success' => false,
                'message' => __('Ese usuario no puede contabilizar horas en este equipo.'),
            ], 422);
        }

        return $logger;
    }

    private function memberCanLogTime(Team $team, User $member): bool
    {
        if ((int) $team->user_id === (int) $member->id)
        {
            return true;
        }

        $role = $member->membership->role ?? null;

        return in_array($role, ['admin', 'collaborator', 'employee'], true);
    }

    private function openTimer(Task $task, int $userId): ?Time
    {
        return Time::withoutGlobalScope('team')
            ->where('team_id', $task->team_id)
            ->where('task_id', $task->id)
            ->where('user_id', $userId)
            ->whereNull('end_time')
            ->first();
    }

    /**
     * @param  Collection<int, Time>  $times
     */
    private function loggedSeconds(Collection $times): int
    {
        $now = now()->getTimestamp();
        $total = 0;

        foreach ($times as $time)
        {
            if (! $time->start_time)
            {
                continue;
            }

            $end = $time->end_time ? $time->end_time->getTimestamp() : $now;
            $total += max(0, $end - $time->start_time->getTimestamp());
        }

        return $total;
    }

    /**
     * Obtiene el tiempo total invertido en una tarea.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function time(Request $request, $id)
    {
        $task = Task::with(['times' => function ($query)
        {
            $query->whereNotNull('end_time')->orderBy('start_time', 'desc');
        }, 'project', 'status'])->findOrFail($id);

        // Validar permisos
        if ($task->responsible_id !== $request->user()->id && ! $request->user()->hasRole('admin'))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para ver el tiempo de esta tarea.'),
            ], 403);
        }

        // Calcular tiempo total
        $totalSeconds = $task->times->sum(function ($time)
        {
            return $time->start_time->diffInSeconds($time->end_time);
        });

        // Tiempo activo (si existe)
        $activeTime = $task->times()->where('user_id', $request->user()->id)
            ->whereNull('end_time')
            ->first();

        $entries = $task->times->map(function ($time)
        {
            $duration = $time->start_time->diffInSeconds($time->end_time);

            return [
                'id' => $time->id,
                'user' => [
                    'id' => $time->user->id,
                    'name' => $time->user->name,
                ],
                'started_at' => $time->start_time->toIso8601String(),
                'ended_at' => $time->end_time->toIso8601String(),
                'duration_seconds' => $duration,
                'duration_formatted' => gmdate('H:i:s', $duration),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'task' => [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'status' => [
                        'id' => $task->status?->id,
                        'name' => $task->status?->name,
                        'translated_name' => $task->status?->translated_name,
                    ],
                    'project' => $task->project ? [
                        'id' => $task->project->id,
                        'name' => $task->project->name,
                    ] : null,
                ],
                'total_seconds' => $totalSeconds,
                'total_formatted' => gmdate('H:i:s', $totalSeconds),
                'total_hours' => round($totalSeconds / 3600, 2),
                'active_time' => $activeTime ? [
                    'id' => $activeTime->id,
                    'started_at' => $activeTime->start_time->toIso8601String(),
                ] : null,
                'entries' => $entries,
            ],
        ]);
    }

    /**
     * Actualiza el estado de una tarea.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateStatus(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        // Validar permisos
        if (! $task->canChangeStatus($request->user()))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para cambiar el estado de esta tarea.'),
            ], 403);
        }

        $validated = $request->validate([
            'status_id' => 'required|exists:task_statuses,id',
        ]);

        $task->update([
            'status_id' => $validated['status_id'],
        ]);

        $task->load('status');

        return response()->json([
            'success' => true,
            'message' => __('Estado actualizado correctamente.'),
            'data' => [
                'task_id' => $task->id,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
            ],
        ]);
    }

    /**
     * Update task fields (title, description, dates, responsible, status, order).
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        $isAssignee = (int) $task->responsible_id === (int) $request->user()->id;
        if (! $isAssignee && ! $request->user()->hasRole('admin'))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para editar esta tarea.'),
            ], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'status_id' => 'sometimes|required|integer|exists:task_statuses,id',
            'responsible_id' => 'sometimes|nullable|integer|exists:users,id',
            'estimated_hours' => 'sometimes|nullable|numeric|min:0',
            'category_id' => 'sometimes|nullable|integer|exists:categories,id',
            'start_date' => 'sometimes|nullable|date',
            'due_date' => 'sometimes|nullable|date|after_or_equal:start_date',
            'order' => 'sometimes|nullable|integer|min:0',
        ]);

        if (array_key_exists('responsible_id', $validated) && ! $this->userMayReassignTask($request->user(), $task, $validated['responsible_id']))
        {
            return response()->json([
                'success' => false,
                'message' => __('Solo el responsable del proyecto puede cambiar el responsable de la tarea.'),
            ], 403);
        }

        if (array_key_exists('estimated_hours', $validated) && ! $this->userMayChangeEstimate($request->user(), $task, $validated['estimated_hours']))
        {
            return response()->json([
                'success' => false,
                'message' => __('Solo el responsable del proyecto puede cambiar el tiempo estimado.'),
            ], 403);
        }

        $projectEnd = $task->project()->withoutGlobalScopes()->value('date_end');
        if (array_key_exists('due_date', $validated) && $this->dueDateIsAfterProjectEnd($validated['due_date'], $projectEnd))
        {
            return response()->json([
                'success' => false,
                'message' => __('La fecha de entrega no puede ser posterior a la del proyecto.'),
            ], 422);
        }

        $task->update($validated);
        $task->load(['status', 'category', 'project', 'responsible']);

        return response()->json([
            'success' => true,
            'message' => __('Tarea actualizada correctamente.'),
            'data' => [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'order' => $task->order,
                'estimated_hours' => $task->estimated_hours,
                'start_date' => $task->start_date?->format('Y-m-d'),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'category_id' => $task->category_id,
                'category' => $task->category ? [
                    'id' => $task->category->id,
                    'name' => $task->category->name,
                ] : null,
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
                'responsible' => [
                    'id' => $task->responsible?->id,
                    'name' => $task->responsible?->name,
                    'email' => $task->responsible?->email,
                ],
                'project' => $task->project ? [
                    'id' => $task->project->id,
                    'name' => $task->project->name,
                ] : null,
                'attachment' => $task->attachmentUrl(),
            ],
        ]);
    }

    /**
     * Client reply on a task that is in review: suggest changes (back to to-do) or mark it done.
     *
     * @param  int  $id
     */
    public function clientFeedback(Request $request, $id): JsonResponse
    {
        $task = Task::withoutGlobalScope('team')->find($id);

        if (! $task)
        {
            return response()->json([
                'success' => false,
                'message' => __('No se encontró la tarea.'),
            ], 404);
        }

        $project = $this->projectForClientTask($request->user(), $task);

        if ($project instanceof JsonResponse)
        {
            return $project;
        }

        $request->validate([
            'action' => 'required|in:suggest,complete',
            'message' => 'nullable|string|max:5000',
            'attachment' => 'nullable|file|image|max:10240',
            'keep_original' => 'nullable|boolean',
        ]);

        $task->load('status');
        $previous = $task->status?->name;
        $action = (string) $request->input('action');
        $message = trim((string) $request->input('message', ''));
        $hasNotes = TaskCommunication::where('task_id', $task->id)->exists();

        if ($action === 'complete' && $previous !== 'REVIEW')
        {
            return response()->json([
                'success' => false,
                'message' => __('Solo puedes responder tareas que están en revisión.'),
            ], 422);
        }

        if ($action === 'suggest' && (in_array($previous, ['DONE', 'CANCELLED'], true) || (! $hasNotes && $previous !== 'REVIEW')))
        {
            return response()->json([
                'success' => false,
                'message' => in_array($previous, ['DONE', 'CANCELLED'], true)
                    ? __('No puedes sugerir cambios en una tarea terminada.')
                    : __('Solo puedes responder tareas que están en revisión.'),
            ], 422);
        }

        if ($action === 'suggest' && $message === '')
        {
            return response()->json([
                'success' => false,
                'message' => __('Cuéntanos qué habría que cambiar.'),
            ], 422);
        }

        $this->storeClientImage($task, $request, true);

        if ($action === 'suggest')
        {
            $note = 'Sugerencia del cliente ('.now()->format('d/m/Y')."):\n".$message;
            $task->description = trim(($task->description ? $task->description."\n\n" : '').$note);

            TaskCommunication::create([
                'task_id' => $task->id,
                'user_id' => $request->user()->id,
                'recipients' => ['responsible'],
                'method' => 'internal',
                'subject' => 'Sugerencia de cambios',
                'message' => $message,
                'sent_at' => now(),
            ]);

            $this->notifyCollaboratorsOfChange($task, $project, $request->user(), $message);

            $nextStatus = TaskStatus::where('name', 'TO_DO')->firstOrFail();
        } else
        {
            $nextStatus = TaskStatus::where('name', 'DONE')->firstOrFail();
        }

        $task->status_id = $nextStatus->id;
        $task->save();
        $task->load('status');

        return response()->json([
            'success' => true,
            'message' => $action === 'suggest'
                ? ($previous === 'TO_DO'
                    ? __('Sugerencia enviada.')
                    : __('Sugerencia enviada. La tarea volvió a por hacer.'))
                : __('Tarea marcada como completada.'),
            'data' => [
                'id' => $task->id,
                'attachment' => $task->attachmentUrl(),
                'status' => [
                    'id' => $task->status?->id,
                    'name' => $task->status?->name,
                    'translated_name' => $task->status?->translated_name,
                ],
            ],
        ]);
    }

    private function notifyCollaboratorsOfChange(Task $task, Project $project, User $client, string $message): void
    {
        $task->setRelation('project', $project);
        $project->loadMissing('responsible');
        $task->loadMissing('responsible');

        $recipients = $project->participants()->get()
            ->concat(collect([$project->responsible, $task->responsible])->filter())
            ->unique('id')
            ->reject(function (User $user) use ($client)
            {
                return (int) $user->id === (int) $client->id || ! filled($user->email);
            });

        if ($recipients->isEmpty())
        {
            return;
        }

        $taskUrl = rtrim((string) config('services.projects.url'), '/')
            .'/projects/'.$project->id.'/board?task='.$task->id;

        $pending = Mail::to($recipients->pluck('email')->all());
        $mailable = new ClientChangeRequestMail($task, $message, $client->name, $taskUrl);

        if (app()->environment('local', 'testing'))
        {
            $pending->send($mailable);
        } else
        {
            $pending->queue($mailable);
        }
    }

    private function storeClientImage(Task $task, Request $request, bool $replace): void
    {
        if (! $request->hasFile('attachment'))
        {
            return;
        }

        $uploaded = $request->file('attachment');
        if (! $uploaded instanceof UploadedFile)
        {
            return;
        }

        $keepOriginal = filter_var($request->input('keep_original'), FILTER_VALIDATE_BOOLEAN);
        $file = app(TaskImageOptimizer::class)->apply($uploaded, $keepOriginal);

        if ($replace && $task->getMedia('attachments')->isNotEmpty())
        {
            $task->clearMediaCollection('attachments');
        }

        $task->addMedia($file)->toMediaCollection('attachments');
    }

    /**
     * Replace the task image. Same rules as the kanban: one image, 10 MB max.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function storeAttachment(Request $request, $id)
    {
        $task = $this->taskForAttachment($request, $id);
        if ($task instanceof JsonResponse)
        {
            return $task;
        }

        $request->validate([
            'attachment' => 'required|file|image|max:10240',
        ]);

        $task->clearMediaCollection('attachments');
        $task->addMediaFromRequest('attachment')->toMediaCollection('attachments');
        $task->refresh();

        return response()->json([
            'success' => true,
            'message' => __('Adjunto guardado correctamente.'),
            'data' => [
                'id' => $task->id,
                'attachment' => $task->attachmentUrl(),
            ],
        ]);
    }

    /**
     * Remove the task image.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroyAttachment(Request $request, $id)
    {
        $task = $this->taskForAttachment($request, $id);
        if ($task instanceof JsonResponse)
        {
            return $task;
        }

        $task->clearMediaCollection('attachments');

        return response()->json([
            'success' => true,
            'message' => __('Adjunto eliminado correctamente.'),
            'data' => [
                'id' => $task->id,
                'attachment' => null,
            ],
        ]);
    }

    /**
     * Keeping the same assignee is allowed. A different person requires the project responsible.
     */
    private function userMayReassignTask(User $user, Task $task, mixed $responsibleId): bool
    {
        $next = $responsibleId !== null && $responsibleId !== '' ? (int) $responsibleId : null;
        $current = $task->responsible_id !== null ? (int) $task->responsible_id : null;

        if ($next === $current)
        {
            return true;
        }

        return $this->userIsProjectResponsible($user, $task);
    }

    /**
     * Keeping the same estimate is allowed. A different value requires the project responsible.
     */
    private function userMayChangeEstimate(User $user, Task $task, mixed $hours): bool
    {
        $next = $hours === null || $hours === '' ? null : round((float) $hours, 2);
        $current = $task->estimated_hours === null ? null : round((float) $task->estimated_hours, 2);

        if ($next === $current)
        {
            return true;
        }

        return $this->userIsProjectResponsible($user, $task);
    }

    private function userIsProjectResponsible(User $user, Task $task): bool
    {
        $projectResponsibleId = $task->project()->value('responsible_id');

        return $projectResponsibleId !== null && (int) $projectResponsibleId === (int) $user->id;
    }

    private function dueDateIsAfterProjectEnd(mixed $dueDate, mixed $projectEnd): bool
    {
        if ($dueDate === null || $dueDate === '' || $projectEnd === null || $projectEnd === '')
        {
            return false;
        }

        return substr((string) $dueDate, 0, 10) > substr((string) $projectEnd, 0, 10);
    }

    /**
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function taskForAttachment(Request $request, $id): Task|JsonResponse
    {
        $task = Task::withoutGlobalScope('team')->find($id);

        if (! $task)
        {
            return response()->json([
                'success' => false,
                'message' => __('No se encontró la tarea.'),
            ], 404);
        }

        $project = $this->projectForClientTask($request->user(), $task);
        if (! $project instanceof JsonResponse)
        {
            return response()->json([
                'success' => false,
                'message' => __('La imagen se adjunta al sugerir cambios.'),
            ], 403);
        }

        $scoped = Task::find($id);
        if (! $scoped)
        {
            return $project;
        }

        $denied = $this->denyUnlessCanManageTask($request, $scoped);
        if ($denied)
        {
            return $denied;
        }

        return $scoped;
    }

    private function projectForClientTask(User $user, Task $task): Project|JsonResponse
    {
        $project = Project::query()
            ->withoutGlobalScope('team')
            ->withoutGlobalScope('ownership')
            ->where('board_id', $task->board_id)
            ->where('team_id', $task->team_id)
            ->first();

        if (! $project || ! $project->viewedAsClient($user) || ! $user->can('view', $project))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para responder esta tarea.'),
            ], 403);
        }

        return $project;
    }

    private function denyUnlessCanManageTask(Request $request, Task $task)
    {
        if ($task->responsible_id !== $request->user()->id && ! $request->user()->hasRole('admin'))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para editar esta tarea.'),
            ], 403);
        }

        return null;
    }

    /**
     * Time entries logged against a task.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function activities($id)
    {
        $task = Task::findOrFail($id);
        $agentTimeIds = $this->agentTimeIds($task);

        $times = Time::where('task_id', $task->id)
            ->with('user')
            ->orderByDesc('start_time')
            ->get();

        $totalSeconds = 0;
        $entries = $times->map(function (Time $time) use (&$totalSeconds, $agentTimeIds)
        {
            $seconds = $time->duration_seconds;
            if ((! $seconds || $seconds < 0) && $time->start_time && $time->end_time)
            {
                $seconds = max(0, $time->end_time->getTimestamp() - $time->start_time->getTimestamp());
            }
            if ((! $seconds || $seconds < 0) && $time->start_time && ! $time->end_time)
            {
                $seconds = max(0, now()->getTimestamp() - $time->start_time->getTimestamp());
            }
            $seconds = max(0, (int) $seconds);
            $totalSeconds += $seconds;

            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);

            $isAgent = in_array((int) $time->id, $agentTimeIds, true) || CursorCloudAgentService::isAgentNote($time->description);

            return [
                'id' => $time->id,
                'actor' => $isAgent ? 'agent' : 'user',
                'user_name' => $isAgent ? null : ($time->user?->name ?? 'Sistema'),
                'description' => $isAgent
                    ? CursorCloudAgentService::visibleAgentNote($time->description)
                    : ($time->description ?: null),
                'duration_formatted' => $hours > 0 ? sprintf('%dh %dm', $hours, $minutes) : sprintf('%dm', $minutes),
                'start_time' => $time->start_time?->toIso8601String(),
                'end_time' => $time->end_time?->toIso8601String(),
                'is_running' => $time->isRunning(),
            ];
        });

        $totalSeconds = max(0, (int) $totalSeconds);
        $totalHours = intdiv($totalSeconds, 3600);
        $totalMinutes = intdiv($totalSeconds % 3600, 60);

        return response()->json([
            'success' => true,
            'data' => [
                'total_seconds' => $totalSeconds,
                'total_formatted' => $totalHours > 0
                    ? sprintf('%dh %dmin', $totalHours, $totalMinutes)
                    : ($totalMinutes > 0 ? sprintf('%dmin', $totalMinutes) : '0min'),
                'times' => $entries->values()->all(),
            ],
        ]);
    }

    /**
     * @return list<int>
     */
    private function agentTimeIds(Task $task): array
    {
        if (! $task->board_id)
        {
            return [];
        }

        $project = Project::query()->where('board_id', $task->board_id)->first();
        if (! $project)
        {
            return [];
        }

        app(CursorCloudAgentService::class)->syncRunningNote($project);

        return collect(data_get($project->fresh()->data, 'cursor_agent.time_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Communication history for a task, including client replies.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function communications(Request $request, $id)
    {
        $task = Task::withoutGlobalScope('team')->find($id);

        if (! $task)
        {
            return response()->json([
                'success' => false,
                'message' => __('No se encontró la tarea.'),
            ], 404);
        }

        $project = $this->projectForClientTask($request->user(), $task);
        $asClient = ! $project instanceof JsonResponse;

        if (! $asClient)
        {
            $scoped = Task::find($id);
            if (! $scoped)
            {
                return $project;
            }

            $task = $scoped;
        }

        $viewerId = (int) $request->user()->id;
        $communications = TaskCommunication::where('task_id', $task->id)
            ->with('user')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (TaskCommunication $communication) use ($asClient, $viewerId)
            {
                $formatted = $this->formatCommunication($communication);

                if ($asClient)
                {
                    $formatted['sender_name'] = (int) $communication->user_id === $viewerId ? 'Tú' : 'Equipo';
                }

                return $formatted;
            });

        return response()->json([
            'success' => true,
            'data' => $communications,
        ]);
    }

    /**
     * Send a task consultation to the responsible and/or the client.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function storeCommunication(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        $validated = $request->validate([
            'recipients' => 'required|array|min:1',
            'recipients.*' => 'in:responsible,client',
            'message' => 'required|string',
            'subject' => 'nullable|string|max:255',
        ]);

        $recipients = array_values(array_unique($validated['recipients']));
        $subject = $validated['subject'] ?? 'Consulta sobre tarea';

        $communication = TaskCommunication::create([
            'task_id' => $task->id,
            'user_id' => $request->user()->id,
            'recipients' => $recipients,
            'method' => 'email',
            'subject' => $subject,
            'message' => $validated['message'],
            'response_token' => in_array('client', $recipients, true) ? Str::random(64) : null,
            'sent_at' => now(),
        ]);

        if (app()->environment('local', 'testing'))
        {
            SendTaskCommunication::dispatchSync($communication);
        } else
        {
            SendTaskCommunication::dispatch($communication)->onQueue('task-communications');
        }

        $communication->load('user');

        return response()->json([
            'success' => true,
            'message' => $this->communicationStatusMessage($recipients),
            'data' => $this->formatCommunication($communication),
        ]);
    }

    /**
     * @param  array<int, string>  $recipients
     */
    private function communicationStatusMessage(array $recipients): string
    {
        $queued = ! app()->environment('local', 'testing');
        $messages = [];

        if (in_array('responsible', $recipients, true))
        {
            $messages[] = $queued ? __('Email al responsable en cola') : __('Email enviado al responsable');
        }

        if (in_array('client', $recipients, true))
        {
            $messages[] = $queued ? __('Email al cliente en cola') : __('Email enviado al cliente');
        }

        return implode(' y ', $messages);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCommunication(TaskCommunication $communication): array
    {
        $recipients = $communication->recipients ?? [];
        $labels = [];

        if (in_array('responsible', $recipients, true))
        {
            $labels[] = 'Responsable';
        }

        if (in_array('client', $recipients, true))
        {
            $labels[] = 'Cliente';
        }

        return [
            'id' => $communication->id,
            'method' => $communication->method,
            'subject' => $communication->subject,
            'message' => $communication->message,
            'recipients' => $recipients,
            'recipients_display' => implode(', ', $labels),
            'sender_name' => $communication->user?->name ?? 'Sistema',
            'created_at' => $communication->created_at?->toIso8601String(),
            'has_response' => filled($communication->response),
            'response' => $communication->response,
            'response_at' => $communication->response_at?->toIso8601String(),
        ];
    }

    /**
     * Public landing for the client consultation link. Task list only: no times or activity.
     */
    public function showClientConsultation(string $token)
    {
        $communication = $this->findClientConsultation($token);
        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Consulta no encontrada.'),
            ], 404);
        }

        if (! $communication->client_visited_at)
        {
            $communication->update(['client_visited_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'data' => $this->presentClientConsultation($communication),
        ]);
    }

    /**
     * Store the client reply from the public consultation link.
     */
    public function storeClientConsultation(Request $request, string $token)
    {
        $communication = $this->findClientConsultation($token);
        if (! $communication)
        {
            return response()->json([
                'success' => false,
                'message' => __('Consulta no encontrada.'),
            ], 404);
        }

        if ($communication->response)
        {
            return response()->json([
                'success' => false,
                'message' => __('Ya se ha respondido a esta comunicación previamente.'),
            ], 422);
        }

        $validated = $request->validate([
            'response' => 'required|string',
            'action' => 'required|in:respond_todo,mark_complete',
        ]);

        $now = now();
        $task = $communication->task;

        $communication->update([
            'response' => $validated['response'],
            'response_at' => $now,
            'client_responded_at' => $communication->client_visited_at ? $now : null,
        ]);

        $statusToDo = TaskStatus::where('name', 'TO_DO')->value('id');
        $statusDone = TaskStatus::where('name', 'DONE')->value('id');

        if ($validated['action'] === 'respond_todo' && $statusToDo)
        {
            $task->update(['status_id' => $statusToDo]);
        }

        if ($validated['action'] === 'mark_complete' && $statusDone)
        {
            $task->update(['status_id' => $statusDone]);
        }

        if ($communication->client_visited_at && $communication->client_responded_at)
        {
            $durationSeconds = $communication->client_responded_at->diffInSeconds($communication->client_visited_at);
            $userId = $task->responsible_id ?? \App\Models\Team::find($task->team_id)?->users()->first()?->id;

            if ($userId)
            {
                Time::create([
                    'team_id' => $task->team_id,
                    'user_id' => $userId,
                    'task_id' => $task->id,
                    'description' => __('Client view and response (non-billable)'),
                    'start_time' => $communication->client_visited_at,
                    'end_time' => $communication->client_responded_at,
                    'duration_seconds' => $durationSeconds,
                    'is_billable' => false,
                ]);
            }
        }

        $communication->refresh();

        return response()->json([
            'success' => true,
            'message' => __('Tu respuesta ha sido enviada correctamente.'),
            'data' => $this->presentClientConsultation($communication),
        ]);
    }

    private function findClientConsultation(string $token): ?TaskCommunication
    {
        if (strlen($token) !== 64)
        {
            return null;
        }

        return TaskCommunication::with(['task.project.enterprise', 'task.status', 'user'])
            ->where('response_token', $token)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentClientConsultation(TaskCommunication $communication): array
    {
        $task = $communication->task;
        $project = $task?->project;
        $tasks = collect();

        if ($project?->board_id)
        {
            $tasks = Task::withoutGlobalScopes()
                ->where('board_id', $project->board_id)
                ->with('status')
                ->orderBy('order')
                ->get()
                ->map(function (Task $item) use ($task)
                {
                    return [
                        'id' => $item->id,
                        'title' => $item->title,
                        'status' => $item->status?->name,
                        'status_label' => $this->taskStatusLabel($item->status?->name),
                        'is_current' => $task && (int) $item->id === (int) $task->id,
                    ];
                })
                ->values();
        }

        return [
            'enterprise' => $project?->enterprise?->name,
            'project' => $project ? [
                'id' => $project->id,
                'name' => $project->name,
            ] : null,
            'task' => $task ? [
                'id' => $task->id,
                'title' => $task->title,
            ] : null,
            'sender_name' => $communication->user?->name ?? 'Sistema',
            'message' => $communication->message,
            'sent_at' => $communication->created_at?->toIso8601String(),
            'has_response' => filled($communication->response),
            'response' => $communication->response,
            'response_at' => $communication->response_at?->toIso8601String(),
            'tasks' => $tasks,
        ];
    }

    private function taskStatusLabel(?string $name): string
    {
        return match ($name)
        {
            'TO_DO' => 'Por hacer',
            'IN_PROGRESS' => 'En progreso',
            'REVIEW' => 'En revisión',
            'DONE' => 'Completado',
            default => '—',
        };
    }

    /**
     * Soft-delete a task.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Request $request, $id)
    {
        $task = Task::findOrFail($id);

        if ($task->responsible_id !== $request->user()->id && ! $request->user()->hasRole('admin'))
        {
            return response()->json([
                'success' => false,
                'message' => __('No tienes permiso para eliminar esta tarea.'),
            ], 403);
        }

        $task->delete();

        return response()->json([
            'success' => true,
            'message' => __('Tarea eliminada correctamente.'),
        ]);
    }
}
