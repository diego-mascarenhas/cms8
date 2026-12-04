<?php

namespace App\Services;

use App\Models\AgentConversationMessage;
use App\Models\Contact;
use App\Models\List60;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One short line when someone opens the assistant, once per calendar day.
 * Only the few most urgent items: overdue work, people to talk to, a quote to write, something to invoice.
 */
class AssistantDayBriefService
{
    public const META_KIND = 'day_brief';

    public function __construct(
        private readonly AgentConversationContextService $conversations,
    ) {}

    /**
     * Store today's line on the active assistant thread when there is something critical and it was not said yet.
     */
    public function deliver(User $user, Team $team): ?string
    {
        try
        {
            $date = now()->toDateString();
            if ($this->alreadyDelivered($user, $team, $date))
            {
                return null;
            }

            $sentence = $this->sentence($user, $team);
            if ($sentence === null)
            {
                return null;
            }

            $this->conversations->persistAgentReply(
                $user->id,
                $sentence,
                [],
                ['kind' => self::META_KIND, 'date' => $date],
                [],
                [],
                $team->id,
            );

            return $sentence;
        } catch (\Throwable $e)
        {
            report($e);

            return null;
        }
    }

    public function sentence(User $user, Team $team): ?string
    {
        $clauses = $this->clauses($user, $team);
        if ($clauses === [])
        {
            return null;
        }

        if (count($clauses) === 1)
        {
            return 'Hoy tenés '.$clauses[0].'.';
        }

        $last = array_pop($clauses);

        return 'Hoy tenés '.implode(', ', $clauses).' y '.$last.'.';
    }

    /**
     * @return list<string>
     */
    private function clauses(User $user, Team $team): array
    {
        $candidates = [];

        if ($team->hasModule('tasks'))
        {
            $overdue = $this->openTasks($user, $team)
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', now()->toDateString())
                ->count();
            if ($overdue > 0)
            {
                $candidates[] = $this->countClause($overdue, 'tarea vencida', 'tareas vencidas');
            } else
            {
                $dueToday = $this->openTasks($user, $team)
                    ->whereDate('due_date', now()->toDateString())
                    ->count();
                if ($dueToday > 0)
                {
                    $candidates[] = $this->countClause($dueToday, 'tarea para hoy', 'tareas para hoy');
                }
            }
        }

        if ($team->hasModule('list60'))
        {
            $contacts = $this->contactsToTalkTo($user, $team);
            if ($contacts > 0)
            {
                $candidates[] = $this->countClause($contacts, 'contacto para conversar', 'contactos para conversar');
            }
        }

        if ($team->hasModule('projects'))
        {
            $quotes = $this->projectsInStatus($user, $team, ProjectStatus::STATUS_BUDGET);
            if ($quotes > 0)
            {
                $candidates[] = $this->countClause($quotes, 'presupuesto por hacer', 'presupuestos por hacer');
            }

            $toInvoice = $this->projectsInStatus($user, $team, ProjectStatus::STATUS_TO_INVOICE);
            if ($toInvoice > 0)
            {
                $candidates[] = $this->countClause($toInvoice, 'proyecto por facturar', 'proyectos por facturar');
            }
        }

        return array_slice($candidates, 0, 3);
    }

    private function alreadyDelivered(User $user, Team $team, string $date): bool
    {
        $query = AgentConversationMessage::query()
            ->where('agent', AgentConversationContextService::AGENT_NAME)
            ->where('role', 'assistant')
            ->whereHas('conversation', function (Builder $query) use ($user, $team): void
            {
                $query->where('user_id', $user->id)
                    ->where('team_id', $team->id);
            });

        // meta is a text column (not json/jsonb); Postgres needs an explicit cast for ->>.
        $this->whereMetaEquals($query, 'kind', self::META_KIND);
        $this->whereMetaEquals($query, 'date', $date);

        return $query->exists();
    }

    /**
     * @param  Builder<\App\Models\AgentConversationMessage>  $query
     */
    private function whereMetaEquals(Builder $query, string $key, string $value): void
    {
        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'pgsql')
        {
            $query->whereRaw('(meta::jsonb->>?) = ?', [$key, $value]);

            return;
        }

        if ($driver === 'sqlite')
        {
            $query->whereRaw('json_extract(meta, ?) = ?', ['$.'.$key, $value]);

            return;
        }

        $query->where('meta->'.$key, $value);
    }

    private function openTasks(User $user, Team $team): Builder
    {
        $doneStatusId = TaskStatus::query()->where('name', 'DONE')->value('id');

        $query = Task::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('responsible_id', $user->id)
            ->whereNull('deleted_at');

        if ($doneStatusId)
        {
            $query->where('status_id', '!=', $doneStatusId);
        }

        return $query;
    }

    private function contactsToTalkTo(User $user, Team $team): int
    {
        $today = now()->toDateString();

        return List60::query()
            ->where('responsible_id', $user->id)
            ->whereIn('contact_id', function ($query) use ($team): void
            {
                $query->select('id')
                    ->from((new Contact)->getTable())
                    ->where('team_id', $team->id)
                    ->whereNull('deleted_at');
            })
            ->where(function (Builder $query) use ($today): void
            {
                $query->whereHas('status', fn (Builder $status) => $status->where('name', 'Sin contactar'))
                    ->orWhere(function (Builder $due) use ($today): void
                    {
                        $due->whereDate('date_next', '<=', $today)
                            ->whereHas('status', fn (Builder $status) => $status->where('name', '!=', 'Parado'));
                    });
            })
            ->count();
    }

    private function projectsInStatus(User $user, Team $team, int $statusId): int
    {
        return Project::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('responsible_id', $user->id)
            ->where('status_id', $statusId)
            ->whereNull('deleted_at')
            ->count();
    }

    private function countClause(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }
}
