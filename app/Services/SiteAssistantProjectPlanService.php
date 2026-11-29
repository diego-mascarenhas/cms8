<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskCommunication;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

class SiteAssistantProjectPlanService
{
    public function __construct(
        protected CursorCloudAgentService $agents,
    ) {}

    /**
     * @return list<array{id: int, name: string, has_repository: bool, changes: list<string>}>
     */
    public function listForEmail(Team $team, string $email): array
    {
        $projects = [];
        foreach ($this->projectsForEmail($team, $email) as $project)
        {
            $projects[] = [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'has_repository' => $this->repository($project) !== '',
                'changes' => $this->openChangeTitles($project),
            ];
            if (count($projects) === 8)
            {
                break;
            }
        }

        return $projects;
    }

    /**
     * @return array{project_id: int, task_id: int, name: string, has_repository: bool}
     */
    public function note(Team $team, User $actor, string $email, int $projectId, string $note, ?int $taskId = null): array
    {
        $project = $this->projectForEmail($team, $email, $projectId);
        $note = trim($note);
        if ($note === '')
        {
            throw new RuntimeException('El cambio está vacío.');
        }

        $task = $this->planningTask($project, $note, $taskId);
        TaskCommunication::query()->create([
            'task_id' => $task->id,
            'user_id' => $this->clientUserId($email) ?? $actor->id,
            'recipients' => ['responsible'],
            'method' => 'internal',
            'subject' => 'Sugerencia de cambios',
            'message' => $note,
            'sent_at' => now(),
        ]);

        return [
            'project_id' => (int) $project->id,
            'task_id' => (int) $task->id,
            'name' => (string) $project->name,
            'has_repository' => $this->repository($project) !== '',
        ];
    }

    /**
     * @return array{project_id: int, name: string, branch: string, task_ids: list<int>}
     */
    public function launch(Team $team, User $actor, string $email, int $projectId): array
    {
        $project = $this->projectForEmail($team, $email, $projectId);
        $repository = $this->repository($project);
        if ($repository === '')
        {
            throw new RuntimeException('Ese proyecto no tiene repositorio.');
        }

        $todo = TaskStatus::query()->where('name', 'TO_DO')->first();
        $tasks = $todo === null || ! $project->board_id
            ? collect()
            : Task::withoutGlobalScopes()
                ->where('board_id', $project->board_id)
                ->where('status_id', $todo->id)
                ->orderBy('id')
                ->get();
        if ($tasks->isEmpty())
        {
            throw new RuntimeException('Todavía no quedó un cambio para implementar.');
        }

        $prompt = $this->prompt($project, $tasks->all());
        $agent = $this->agents->launch($project, $prompt, $repository);
        $tracked = $this->agents->beginTasks($project, $actor, $tasks->pluck('id')->all());
        $data = is_array($project->data) ? $project->data : [];
        $data['cursor_repository'] = $repository;
        $data['cursor_agent'] = [
            'id' => $agent['id'],
            'url' => $agent['url'],
            'branch' => $agent['branch'],
            'phase' => 'processing',
            'task_ids' => $tracked['task_ids'],
            'time_ids' => $tracked['time_ids'],
            'settled' => false,
        ];
        $project->update(['data' => $data]);

        return [
            'project_id' => (int) $project->id,
            'name' => (string) $project->name,
            'branch' => $agent['branch'],
            'task_ids' => $tracked['task_ids'],
        ];
    }

    /**
     * @return list<Project>
     */
    private function projectsForEmail(Team $team, string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '')
        {
            return [];
        }

        return Project::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereHas('client', function ($enterprise) use ($email)
            {
                $enterprise->withoutGlobalScopes()
                    ->whereHas('contacts', function ($contacts) use ($email)
                    {
                        $contacts->withoutGlobalScopes()->whereRaw('LOWER(contacts.email) = ?', [$email]);
                    });
            })
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->all();
    }

    private function projectForEmail(Team $team, string $email, int $projectId): Project
    {
        foreach ($this->projectsForEmail($team, $email) as $project)
        {
            if ((int) $project->id === $projectId)
            {
                return $project;
            }
        }

        throw new RuntimeException('No encuentro ese proyecto en la cuenta.');
    }

    /**
     * @return list<string>
     */
    private function openChangeTitles(Project $project): array
    {
        $todo = TaskStatus::query()->where('name', 'TO_DO')->first();
        if ($todo === null || ! $project->board_id)
        {
            return [];
        }

        return Task::withoutGlobalScopes()
            ->where('board_id', $project->board_id)
            ->where('status_id', $todo->id)
            ->orderByDesc('id')
            ->limit(5)
            ->pluck('title')
            ->map(fn ($title) => trim((string) $title))
            ->filter()
            ->values()
            ->all();
    }

    private function planningTask(Project $project, string $note, ?int $taskId): Task
    {
        if ($taskId !== null && $taskId > 0 && $project->board_id)
        {
            $existing = Task::withoutGlobalScopes()
                ->where('board_id', $project->board_id)
                ->where('id', $taskId)
                ->first();
            if ($existing)
            {
                $existing->description = trim((string) $existing->description."\n\n".$note);
                $existing->save();

                return $existing;
            }
        }

        $boardId = $this->boardId($project);
        $status = TaskStatus::query()->where('name', 'TO_DO')->first();
        if ($status === null)
        {
            throw new RuntimeException('No hay un estado para anotar el cambio.');
        }

        return Task::withoutGlobalScopes()->create([
            'team_id' => $project->team_id,
            'board_id' => $boardId,
            'responsible_id' => $project->responsible_id,
            'title' => Str::limit(preg_replace('/\s+/u', ' ', $note) ?? $note, 80, ''),
            'description' => $note,
            'status_id' => $status->id,
            'start_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'order' => 0,
        ]);
    }

    private function boardId(Project $project): int
    {
        if ($project->board_id)
        {
            return (int) $project->board_id;
        }

        $board = TaskBoard::withoutGlobalScopes()->create([
            'team_id' => $project->team_id,
            'name' => 'Project: '.$project->name,
            'description' => 'Tablero del proyecto '.$project->name,
            'is_default' => false,
            'order' => 0,
        ]);
        $project->update(['board_id' => $board->id]);

        return (int) $board->id;
    }

    private function repository(Project $project): string
    {
        return $this->agents->normalizeRepositoryUrl((string) data_get($project->data, 'cursor_repository', ''));
    }

    /**
     * @param  list<Task>  $tasks
     */
    private function prompt(Project $project, array $tasks): string
    {
        $changes = [];
        foreach ($tasks as $task)
        {
            $changes[] = '### '.$task->title."\n\n".trim((string) $task->description);
        }

        return implode("\n\n", [
            'Implementa en el código cada cambio de la sección "Cambios a implementar".',
            'No inventes requisitos que el cliente no pidió.',
            'Si falta un dato que solo el cliente puede confirmar, detente y escribe la pregunta.',
            'Cuando termines, di qué archivos cambiaste y cómo queda cumplido el pedido.',
            "## Proyecto\n\n- Nombre: ".$project->name,
            "## Cambios a implementar\n\n".implode("\n\n", $changes),
        ]);
    }

    private function clientUserId(string $email): ?int
    {
        $id = Contact::withoutGlobalScopes()
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->whereNotNull('user_id')
            ->value('user_id');

        return $id !== null ? (int) $id : null;
    }
}
