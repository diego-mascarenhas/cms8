<?php

namespace App\Jobs;

use App\Services\Knowledge\KnowledgeIngestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexTeamKnowledgeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $teamId,
    ) {}

    public function handle(KnowledgeIngestService $ingest): void
    {
        if (! $ingest->ragEnabled())
        {
            return;
        }

        $ingest->indexTeam($this->teamId);
    }
}
