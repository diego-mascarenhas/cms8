<?php

namespace App\Http\Controllers;

use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Finance\FinanceCfoBriefService;
use App\Services\Finance\FinanceDailyTotalService;
use App\Services\Finance\InvoiceAnalyticsService;
use App\Services\Finance\InvoicedLineItemsService;
use App\Services\Finance\PaymentReportingCurrencyService;
use App\Services\Finance\ServiceCategoryOptionsService;
use App\Services\Finance\VatReportingService;
use App\Support\SqlDateExpressions;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FinancialDashboardController extends Controller
{
    public function __construct(
        protected InvoiceAnalyticsService $invoiceAnalytics,
        protected InvoicedLineItemsService $invoicedLineItemsService,
        protected PaymentReportingCurrencyService $paymentReportingCurrencyService,
        protected ServiceCategoryOptionsService $serviceCategoryOptionsService,
        protected VatReportingService $vatReportingService,
        protected FinanceCfoBriefService $financeCfoBriefService,
        protected FinanceDailyTotalService $financeDailyTotalService,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Payment::class);

        $payments = Payment::query();
        $reportingCurrency = $this->paymentReportingCurrencyService->reportingCurrencyForCurrentTeam();

        $currentYear = Carbon::now()->year;
        $requestedYear = (int) $request->query('year', $currentYear);
        $selectedYear = $requestedYear > 0 ? $requestedYear : $currentYear;

        $paymentYearSql = SqlDateExpressions::year('payments.date');

        $yearBounds = $payments->clone()->whereNotNull('payments.date')
            ->selectRaw("COALESCE(MIN({$paymentYearSql}), 0) as min_year, COALESCE(MAX({$paymentYearSql}), 0) as max_year")
            ->first();

        $minYear = (int) ($yearBounds->min_year ?? 0);
        $maxYear = (int) ($yearBounds->max_year ?? 0);

        if ($minYear === 0 || $maxYear === 0)
        {
            $minYear = $currentYear;
            $maxYear = $currentYear;
        }

        $minYear = min($minYear, $currentYear);
        $maxYear = max($maxYear, $currentYear);
        $selectedYear = max($minYear, min($selectedYear, $maxYear));
        $availableYears = range($maxYear, $minYear);

        $accounts = $this->paymentReportingCurrencyService->accountBalancesForDisplay();
        $selectedGrain = (string) $request->query('grain', FinanceDailyTotalService::GRAIN_MONTH);
        if (! in_array($selectedGrain, FinanceDailyTotalService::grains(), true))
        {
            $selectedGrain = FinanceDailyTotalService::GRAIN_MONTH;
        }

        $team = auth()->user()->currentTeam;
        $periodTotals = $this->financeDailyTotalService->periodTotals($team, $selectedYear, $selectedGrain);
        $yearTotals = $this->financeDailyTotalService->yearTotals($team, $selectedYear);
        $chartData = $this->financeDailyTotalService->chartSeries($team, $selectedYear, $selectedGrain);

        $currentMonthIncome = $periodTotals['income'];
        $currentMonthExpense = $periodTotals['expense'];
        $currentMonthProfit = $periodTotals['profit'];

        $ytdIncome = $yearTotals['income'];
        $ytdExpense = $yearTotals['expense'];
        $ytdProfit = $yearTotals['profit'];

        $profitMargin = $ytdIncome > 0 ? ($ytdProfit / $ytdIncome) * 100 : 0;
        $exchangeRates = $this->exchangeRateSummary();
        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $selectedYear,
            teamId: auth()->user()?->currentTeam?->id,
        );
        $haciendaShareUrl = $team?->haciendaShareUrl(
            $vatSelection['year'],
            $vatSelection['period'],
        );
        $periodLabels = $this->periodLabels($selectedGrain);

        return view('finance-dashboard.index', compact(
            'accounts',
            'selectedYear',
            'availableYears',
            'selectedGrain',
            'currentMonthIncome',
            'currentMonthExpense',
            'currentMonthProfit',
            'ytdIncome',
            'ytdExpense',
            'ytdProfit',
            'chartData',
            'profitMargin',
            'reportingCurrency',
            'exchangeRates',
            'haciendaShareUrl',
            'periodLabels',
        ));
    }

    public function cfoBrief(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('viewAny', Payment::class);

        $team = auth()->user()->currentTeam;
        $year = (int) $request->input('year', Carbon::now()->year);
        $brief = $this->financeCfoBriefService->remember(
            $team,
            $year > 0 ? $year : (int) Carbon::now()->year,
            $request->boolean('refresh'),
        );

        if ($request->expectsJson())
        {
            return response()->json([
                'brief' => $brief,
            ]);
        }

        return redirect()
            ->route('strategy.analysis')
            ->with('success', __('app.cfo_analysis_ready'));
    }

    public function exchangeRates(Request $request)
    {
        $this->authorize('viewAny', Payment::class);

        $currentYear = Carbon::now()->year;
        $requestedYear = (int) $request->query('year', $currentYear);
        $selectedYear = $requestedYear > 0 ? $requestedYear : $currentYear;

        $quotes = ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->whereIn('target_currency', ['ARS', 'EUR'])
            ->whereYear('date', $selectedYear)
            ->orderByDesc('date')
            ->get();

        $rows = [];
        foreach ($quotes as $quote)
        {
            $date = Carbon::parse($quote->date)->toDateString();
            $rows[$date][$quote->target_currency] = (float) $quote->rate;
            $rows[$date]['fetched_at'] = $quote->fetched_at;
        }

        foreach ($rows as $date => $row)
        {
            $rows[$date]['ars_eur'] = ExchangeRate::rateOnOrBeforeDate('ARS', 'EUR', $date);
        }

        $years = ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->orderByDesc('date')
            ->pluck('date')
            ->map(fn ($date): int => Carbon::parse($date)->year)
            ->unique()
            ->values()
            ->all();

        if (! in_array($currentYear, $years, true))
        {
            array_unshift($years, $currentYear);
        }

        return view('finance-dashboard.exchange-rates', [
            'rows' => $rows,
            'selectedYear' => $selectedYear,
            'availableYears' => $years,
            'exchangeRates' => $this->exchangeRateSummary(),
        ]);
    }

    /**
     * @return array{quote_date: ?string, updated_at: ?Carbon}
     */
    private function exchangeRateSummary(): array
    {
        $quoteDate = ExchangeRate::query()
            ->where('base_currency', 'USD')
            ->max('date');
        $updatedAt = ExchangeRate::query()->max('fetched_at');

        return [
            'quote_date' => $quoteDate ? Carbon::parse($quoteDate)->toDateString() : null,
            'updated_at' => $updatedAt ? Carbon::parse($updatedAt) : null,
        ];
    }

    public function projection(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $team = auth()->user()->currentTeam;
        abort_if($team === null, 403);

        $teamId = (int) $team->id;
        $bounds = $this->invoiceAnalytics->resolveYearBounds($teamId);
        $currentYear = (int) Carbon::now()->year;
        $requestedYear = (int) $request->query('year', $currentYear);
        $selectedYear = max($bounds['min'], min($requestedYear > 0 ? $requestedYear : $currentYear, $bounds['max']));

        $report = $this->invoiceAnalytics->buildYearReport($teamId, $selectedYear);

        return view('finance-dashboard.projection', [
            'report' => $report,
            'selectedYear' => $selectedYear,
            'selectedMonth' => 0,
            'availableYears' => $report['available_years'],
        ]);
    }

    public function invoicedLines(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $team = auth()->user()->currentTeam;
        abort_if($team === null, 403);

        $operation = (string) $request->query('operation', 'sell');
        if (! in_array($operation, ['sell', 'buy'], true))
        {
            abort(404);
        }

        $teamId = (int) $team->id;
        $period = $this->invoicedLineItemsService->resolvePeriodFilter($request);
        $uncategorizedOnly = $request->boolean('uncategorized');
        $items = $this->invoicedLineItemsService->queryItems(
            teamId: $teamId,
            from: $period['from'],
            to: $period['to'],
            operation: $operation,
            uncategorizedOnly: $uncategorizedOnly,
        );

        $display = $this->invoicedLineItemsService->buildDisplayPayload(
            $items,
            $teamId,
            showDescription: true,
            showCategory: true,
        );

        $isIncome = $operation === 'sell';
        $periodLabel = $period['month'] > 0
            ? Carbon::create($period['year'], $period['month'], 1)->translatedFormat('F Y')
            : (string) $period['year'];

        if ($uncategorizedOnly)
        {
            $pageTitle = $isIncome
                ? __('Uncategorized income lines')
                : __('Uncategorized expense lines');
            $pageSubtitle = $isIncome
                ? __('Uncategorized revenue lines for :period', ['period' => $periodLabel])
                : __('Uncategorized expense lines for :period', ['period' => $periodLabel]);
            $emptyMessage = $isIncome
                ? __('No uncategorized income in this period.')
                : __('No uncategorized expenses in this period.');
        } else
        {
            $pageTitle = $isIncome ? __('All invoiced income lines') : __('All invoiced expense lines');
            $pageSubtitle = $isIncome
                ? __('Invoiced revenue lines for :period', ['period' => $periodLabel])
                : __('Invoiced expense lines for :period', ['period' => $periodLabel]);
            $emptyMessage = $isIncome
                ? __('No invoiced income in this period.')
                : __('No invoiced expenses in this period.');
        }

        $canEditCategory = $request->user()->hasRole('admin');

        return view('finance-dashboard.invoiced-lines', [
            'lines' => $display['lines'],
            'totalAmount' => $display['total'],
            'reportingCurrency' => $display['reporting_currency'],
            'conversionComplete' => $display['conversion_complete'],
            'availableYears' => $this->invoicedLineItemsService->availableYearsForTeam($teamId),
            'selectedYear' => $period['year'],
            'selectedMonth' => $period['month'],
            'amountTone' => $isIncome ? 'income' : 'expense',
            'backUrl' => $this->resolveFinanceBackUrl($request),
            'pageTitle' => $pageTitle,
            'pageSubtitle' => $pageSubtitle,
            'emptyMessage' => $emptyMessage,
            'uncategorizedOnly' => $uncategorizedOnly,
            'canEditCategory' => $canEditCategory,
            'categoryOptions' => $canEditCategory
                ? $this->serviceCategoryOptionsService->optionsForInvoiceLines($teamId)
                : [],
        ]);
    }

    /**
     * @return array{profit: string, income: string, expense: string, chart_income: string, chart_profit: string}
     */
    private function periodLabels(string $grain): array
    {
        return match ($grain)
        {
            FinanceDailyTotalService::GRAIN_DAY => [
                'profit' => __('Daily Profit'),
                'income' => __('Daily Income'),
                'expense' => __('Daily Expenses'),
                'chart_income' => __('Income vs Expenses'),
                'chart_profit' => __('Daily Profit'),
            ],
            FinanceDailyTotalService::GRAIN_WEEK => [
                'profit' => __('Weekly Profit'),
                'income' => __('Weekly Income'),
                'expense' => __('Weekly Expenses'),
                'chart_income' => __('Income vs Expenses'),
                'chart_profit' => __('Weekly Profit'),
            ],
            default => [
                'profit' => __('Monthly Profit'),
                'income' => __('Monthly Income'),
                'expense' => __('Monthly Expenses'),
                'chart_income' => __('Income vs Expenses'),
                'chart_profit' => __('Monthly Profit'),
            ],
        };
    }

    private function resolveFinanceBackUrl(Request $request): string
    {
        $return = (string) $request->query('return', '');

        if ($return !== '' && str_starts_with($return, (string) config('app.url')))
        {
            return $return;
        }

        return route('finance-dashboard.index');
    }
}
