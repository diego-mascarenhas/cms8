<?php

namespace App\Console\Commands;

use App\Services\Billing\AiWallet;
use Illuminate\Console\Command;

class GrantMonthlyAiCreditsCommand extends Command
{
    protected $signature = 'ai-wallet:grant-monthly';

    protected $description = 'Top up each team AI wallet to its free monthly credit floor.';

    public function handle(AiWallet $wallet): int
    {
        $granted = $wallet->grantDueMonthlyFree();
        $this->info("Applied the monthly free floor for {$granted} team(s).");

        return self::SUCCESS;
    }
}
