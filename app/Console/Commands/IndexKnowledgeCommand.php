<?php

namespace App\Console\Commands;

use App\Jobs\IndexHelpKnowledgeJob;
use App\Jobs\IndexTeamKnowledgeJob;
use App\Models\Team;
use Illuminate\Console\Command;

class IndexKnowledgeCommand extends Command
{
    protected $signature = 'knowledge:index
                            {--team= : Limit team content indexing to one team id}
                            {--help-docs : Index shared help documentation only}
                            {--sync : Run immediately instead of queueing}';

    protected $description = 'Index help, CMS pages, and project notes into the knowledge store';

    public function handle(): int
    {
        if (! config('knowledge.rag_enabled'))
        {
            $this->warn('Knowledge RAG is disabled (KNOWLEDGE_RAG_ENABLED=false).');

            return self::SUCCESS;
        }

        $sync = (bool) $this->option('sync');
        $helpOnly = (bool) $this->option('help-docs');
        $teamOption = $this->option('team');
        $teamId = is_numeric($teamOption) ? (int) $teamOption : null;

        if ($helpOnly || $teamId === null)
        {
            $this->dispatchHelp($sync);
        }

        if ($helpOnly)
        {
            $this->info('Help knowledge indexing '.($sync ? 'finished' : 'queued').'.');

            return self::SUCCESS;
        }

        $teams = Team::withoutGlobalScopes()
            ->when($teamId !== null, fn ($query) => $query->where('id', $teamId))
            ->orderBy('id')
            ->pluck('id');

        foreach ($teams as $id)
        {
            if ($sync)
            {
                IndexTeamKnowledgeJob::dispatchSync((int) $id);
            } else
            {
                IndexTeamKnowledgeJob::dispatch((int) $id);
            }
        }

        $this->info('Team knowledge indexing '.($sync ? 'finished' : 'queued').' for '.$teams->count().' team(s).');

        return self::SUCCESS;
    }

    private function dispatchHelp(bool $sync): void
    {
        if ($sync)
        {
            IndexHelpKnowledgeJob::dispatchSync();

            return;
        }

        IndexHelpKnowledgeJob::dispatch();
    }
}
