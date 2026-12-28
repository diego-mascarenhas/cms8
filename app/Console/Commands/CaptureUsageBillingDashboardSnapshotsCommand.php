<?php

namespace App\Console\Commands;

use App\Services\Billing\UsageBillingDashboard;
use Illuminate\Console\Command;

class CaptureUsageBillingDashboardSnapshotsCommand extends Command
{
    protected $signature = 'billing:capture-usage-dashboard-snapshots';

    protected $description = 'Capture the cross-team usage billing dashboard snapshot';

    public function handle(UsageBillingDashboard $dashboard): int
    {
        $dashboard->capture();
        $this->info('Usage billing dashboard snapshot captured.');

        return self::SUCCESS;
    }
}
