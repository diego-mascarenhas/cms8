<?php

namespace App\Console\Commands;

use App\Services\Billing\InvoiceCreditNoteSettlementService;
use Illuminate\Console\Command;

class SettleCreditedInvoicesCommand extends Command
{
    protected $signature = 'invoices:settle-credited
                            {--team_id= : Limit to one team}
                            {--dry-run : Preview without writing}';

    protected $description = 'Mark invoices fully covered by credit notes as bonified and clear their outstanding balance';

    public function handle(InvoiceCreditNoteSettlementService $settlementService): int
    {
        $teamId = $this->option('team_id') !== null ? (int) $this->option('team_id') : null;
        $dryRun = (bool) $this->option('dry-run');

        $stats = $settlementService->settleExisting($teamId, $dryRun);

        $this->info(
            'Credited originals matched: '.$stats['matched']
            .' | updated: '.$stats['updated']
            .($dryRun ? ' | dry-run' : ''),
        );

        return self::SUCCESS;
    }
}
