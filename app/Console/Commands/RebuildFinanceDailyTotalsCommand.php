<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Team;
use App\Services\Finance\FinanceDailyTotalService;
use App\Services\Finance\PaymentReportingCurrencyService;
use Illuminate\Console\Command;

class RebuildFinanceDailyTotalsCommand extends Command
{
    protected $signature = 'finance:rebuild-daily-totals {--team=} {--year=}';

    protected $description = 'Rebuild stored daily accountant-book totals used by the finance dashboard.';

    public function handle(
        FinanceDailyTotalService $dailyTotals,
        PaymentReportingCurrencyService $reportingCurrency,
    ): int {
        $year = (int) ($this->option('year') ?: now()->year);
        $teamOption = $this->option('team');
        $teamIds = Invoice::query()
            ->withoutGlobalScopes()
            ->when($teamOption, fn ($query) => $query->where('team_id', (int) $teamOption))
            ->distinct()
            ->pluck('team_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values();

        if ($teamIds->isEmpty() && $teamOption)
        {
            $teamIds = collect([(int) $teamOption])->filter(fn (int $id): bool => $id > 0);
        }

        $count = 0;

        foreach ($teamIds as $teamId)
        {
            $team = Team::query()->find($teamId);

            if ($team === null)
            {
                continue;
            }

            $dailyTotals->rebuildYear($team, $year, $reportingCurrency->reportingCurrencyForTeam($team));
            $count++;
            $this->line("Team {$teamId} daily totals rebuilt for {$year}.");
        }

        $this->info("Processed {$count} team(s).");

        return self::SUCCESS;
    }
}
