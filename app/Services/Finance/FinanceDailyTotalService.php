<?php

namespace App\Services\Finance;

use App\Models\FinanceDailyTotal;
use App\Models\Invoice;
use App\Models\InvoiceSync;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class FinanceDailyTotalService
{
    public const GRAIN_DAY = 'day';

    public const GRAIN_WEEK = 'week';

    public const GRAIN_MONTH = 'month';

    public function __construct(
        private readonly VatHaciendaCsvExportService $vatHaciendaCsvExportService,
        private readonly PaymentReportingCurrencyService $paymentReportingCurrencyService,
    ) {}

    /**
     * @return list<string>
     */
    public static function grains(): array
    {
        return [self::GRAIN_DAY, self::GRAIN_WEEK, self::GRAIN_MONTH];
    }

    public function ensureYear(Team $team, int $year, ?string $reportingCurrency = null): void
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));

        if ($this->yearIsFresh($team, $year, $currency))
        {
            return;
        }

        $this->rebuildYear($team, $year, $currency);
    }

    public function rebuildYear(Team $team, int $year, ?string $reportingCurrency = null): void
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));
        $from = Carbon::create($year, 1, 1)->startOfDay();
        $to = Carbon::create($year, 12, 31)->endOfDay();
        $computed = $this->vatHaciendaCsvExportService->dailyBookTotals(
            (int) $team->id,
            $from,
            $to,
            $currency,
            includeCreditNotes: false,
        );
        $computedAt = now();
        $rows = [];

        for ($day = $from->copy(); $day->lte($to); $day->addDay())
        {
            $key = $day->toDateString();
            $rows[] = [
                'team_id' => (int) $team->id,
                'booked_on' => $key,
                'reporting_currency' => $currency,
                'income' => (float) ($computed['days'][$key]['income'] ?? 0),
                'expense' => (float) ($computed['days'][$key]['expense'] ?? 0),
                'computed_at' => $computedAt,
                'created_at' => $computedAt,
                'updated_at' => $computedAt,
            ];
        }

        DB::transaction(function () use ($team, $year, $currency, $rows): void
        {
            FinanceDailyTotal::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where('reporting_currency', $currency)
                ->whereYear('booked_on', $year)
                ->delete();

            foreach (array_chunk($rows, 100) as $chunk)
            {
                FinanceDailyTotal::withoutGlobalScopes()->insert($chunk);
            }
        });
    }

    /**
     * @return list<array{key: string, label: string, income: float, expense: float, profit: float}>
     */
    public function chartSeries(Team $team, int $year, string $grain, ?string $reportingCurrency = null): array
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));
        $this->ensureYear($team, $year, $currency);
        $grain = in_array($grain, self::grains(), true) ? $grain : self::GRAIN_MONTH;
        $days = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('reporting_currency', $currency)
            ->whereYear('booked_on', $year)
            ->orderBy('booked_on')
            ->get(['booked_on', 'income', 'expense']);

        $buckets = [];

        foreach ($days as $day)
        {
            $date = Carbon::parse($day->booked_on)->startOfDay();
            [$key, $label] = $this->bucketForDate($date, $grain);

            if (! isset($buckets[$key]))
            {
                $buckets[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'income' => 0.0,
                    'expense' => 0.0,
                    'profit' => 0.0,
                ];
            }

            $buckets[$key]['income'] += (float) $day->income;
            $buckets[$key]['expense'] += (float) $day->expense;
        }

        return array_values(array_map(function (array $bucket): array
        {
            $bucket['income'] = round($bucket['income'], 2);
            $bucket['expense'] = round($bucket['expense'], 2);
            $bucket['profit'] = round($bucket['income'] - $bucket['expense'], 2);

            return $bucket;
        }, $buckets));
    }

    /**
     * @return array{income: float, expense: float, profit: float}
     */
    public function periodTotals(Team $team, int $year, string $grain, ?Carbon $onDate = null, ?string $reportingCurrency = null): array
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));
        $this->ensureYear($team, $year, $currency);
        $anchor = ($onDate ?? now())->copy();

        if ((int) $anchor->year !== $year)
        {
            $anchor = Carbon::create($year, 12, 31)->startOfDay();
        }

        [$from, $to] = $this->periodBounds($anchor, $grain, $year);
        $row = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('reporting_currency', $currency)
            ->whereBetween('booked_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(income), 0) as income, COALESCE(SUM(expense), 0) as expense')
            ->first();

        $income = round((float) ($row->income ?? 0), 2);
        $expense = round((float) ($row->expense ?? 0), 2);

        return [
            'income' => $income,
            'expense' => $expense,
            'profit' => round($income - $expense, 2),
        ];
    }

    /**
     * @return array{income: float, expense: float, profit: float}
     */
    public function yearTotals(Team $team, int $year, ?string $reportingCurrency = null): array
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));
        $this->ensureYear($team, $year, $currency);
        $row = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('reporting_currency', $currency)
            ->whereYear('booked_on', $year)
            ->selectRaw('COALESCE(SUM(income), 0) as income, COALESCE(SUM(expense), 0) as expense')
            ->first();

        $income = round((float) ($row->income ?? 0), 2);
        $expense = round((float) ($row->expense ?? 0), 2);

        return [
            'income' => $income,
            'expense' => $expense,
            'profit' => round($income - $expense, 2),
        ];
    }

    /**
     * @return array{income: float, expense: float, profit: float}
     */
    public function rangeTotals(Team $team, Carbon $from, Carbon $to, ?string $reportingCurrency = null): array
    {
        $currency = strtoupper($reportingCurrency ?: $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team));

        for ($year = (int) $from->year; $year <= (int) $to->year; $year++)
        {
            $this->ensureYear($team, $year, $currency);
        }

        $row = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('reporting_currency', $currency)
            ->whereBetween('booked_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(income), 0) as income, COALESCE(SUM(expense), 0) as expense')
            ->first();

        $income = round((float) ($row->income ?? 0), 2);
        $expense = round((float) ($row->expense ?? 0), 2);

        return [
            'income' => $income,
            'expense' => $expense,
            'profit' => round($income - $expense, 2),
        ];
    }

    public function rebuildForInvoice(Invoice $invoice): void
    {
        $teamId = (int) $invoice->team_id;

        if ($teamId <= 0)
        {
            return;
        }

        $team = Team::query()->find($teamId);

        if ($team === null)
        {
            return;
        }

        $years = [];

        if ($invoice->date)
        {
            $years[] = (int) Carbon::parse($invoice->date)->year;
        }

        $originalDate = $invoice->getOriginal('date');

        if (is_string($originalDate) && $originalDate !== '')
        {
            $years[] = (int) Carbon::parse($originalDate)->year;
        }

        $currency = $this->paymentReportingCurrencyService->reportingCurrencyForTeam($team);

        foreach (array_unique($years) as $year)
        {
            $this->rebuildYear($team, $year, $currency);
        }
    }

    private function yearIsFresh(Team $team, int $year, string $currency): bool
    {
        $expectedDays = Carbon::create($year, 12, 31)->dayOfYear;
        $stored = FinanceDailyTotal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('reporting_currency', $currency)
            ->whereYear('booked_on', $year);
        $count = (clone $stored)->count();

        if ($count !== $expectedDays)
        {
            return false;
        }

        $computedAt = (clone $stored)->min('computed_at');

        if ($computedAt === null)
        {
            return false;
        }

        $invoiceTouched = Invoice::withoutGlobalScopes()
            ->withTrashed()
            ->where('team_id', $team->id)
            ->max('updated_at');
        $syncTouched = InvoiceSync::query()
            ->where('team_id', $team->id)
            ->where('provider', 'stripe')
            ->max('updated_at');

        foreach ([$invoiceTouched, $syncTouched] as $touched)
        {
            if ($touched !== null && Carbon::parse($touched)->gt(Carbon::parse($computedAt)))
            {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function bucketForDate(Carbon $date, string $grain): array
    {
        return match ($grain)
        {
            self::GRAIN_DAY => [$date->toDateString(), $date->isoFormat('D MMM')],
            self::GRAIN_WEEK => [
                $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                $date->copy()->startOfWeek(Carbon::MONDAY)->isoFormat('D MMM'),
            ],
            default => [$date->format('Y-m'), $date->isoFormat('MMM YYYY')],
        };
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodBounds(Carbon $anchor, string $grain, int $year): array
    {
        $from = match ($grain)
        {
            self::GRAIN_DAY => $anchor->copy()->startOfDay(),
            self::GRAIN_WEEK => $anchor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay(),
            default => $anchor->copy()->startOfMonth()->startOfDay(),
        };
        $to = match ($grain)
        {
            self::GRAIN_DAY => $anchor->copy()->endOfDay(),
            self::GRAIN_WEEK => $anchor->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay(),
            default => $anchor->copy()->endOfMonth()->endOfDay(),
        };

        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        return [
            $from->lt($yearStart) ? $yearStart : $from,
            $to->gt($yearEnd) ? $yearEnd : $to,
        ];
    }
}
