<?php

namespace App\Jobs;

use App\Services\Knowledge\KnowledgeIngestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IndexHelpKnowledgeJob implements ShouldQueue
{
    use Queueable;

    public function handle(KnowledgeIngestService $ingest): void
    {
        if (! $ingest->ragEnabled())
        {
            return;
        }

        $ingest->indexHelp();
    }
}
