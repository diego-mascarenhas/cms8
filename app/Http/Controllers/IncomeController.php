<?php

namespace App\Http\Controllers;

use App\DataTables\IncomeDataTable;
use App\Models\Payment;
use App\Services\Finance\FinanceDailyTotalService;
use App\Services\Finance\PaymentReportingCurrencyService;
use App\Services\Finance\VatHaciendaCsvExportService;
use App\Services\Finance\VatReportingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncomeController extends Controller
{
    public function __construct(
        private readonly PaymentReportingCurrencyService $paymentReportingCurrencyService,
        private readonly VatReportingService $vatReportingService,
        private readonly VatHaciendaCsvExportService $vatHaciendaCsvExportService,
        private readonly FinanceDailyTotalService $financeDailyTotalService,
    ) {}

    public function index(Request $request, IncomeDataTable $dataTable)
    {
        $this->authorize('viewAny', Payment::class);

        if ($request->ajax() && $request->wantsJson())
        {
            return $dataTable->ajax();
        }

        $accounts = $this->paymentReportingCurrencyService->accountBalancesForDisplay();
        $reportingCurrency = $this->paymentReportingCurrencyService->reportingCurrencyForCurrentTeam();

        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $request->integer('vat_year') ?: null,
            period: $request->string('vat_period')->toString() ?: null,
        );

        $periodRange = $vatSelection['range'];
        $previousPeriodRange = $this->vatReportingService->previousComparableRange($vatSelection);

        $team = auth()->user()->currentTeam;
        $teamId = (int) $team->id;
        $periodIncome = $this->financeDailyTotalService->rangeTotals(
            $team,
            $periodRange['from'],
            $periodRange['to'],
            $reportingCurrency,
        )['income'];
        $previousPeriodIncome = $this->financeDailyTotalService->rangeTotals(
            $team,
            $previousPeriodRange['from'],
            $previousPeriodRange['to'],
            $reportingCurrency,
        )['income'];

        $percentageChange = $previousPeriodIncome > 0
            ? (($periodIncome - $previousPeriodIncome) / $previousPeriodIncome) * 100
            : 0;

        $yearFrom = Carbon::create($vatSelection['year'], 1, 1)->startOfDay();
        $yearTo = $vatSelection['year'] === (int) now()->year
            ? now()->endOfDay()
            : Carbon::create($vatSelection['year'], 12, 31)->endOfDay();

        $yearIncome = $this->financeDailyTotalService->rangeTotals(
            $team,
            $yearFrom,
            $yearTo,
            $reportingCurrency,
        )['income'];

        $previousYearFrom = $yearFrom->copy()->subYear();
        $previousYearTo = $yearTo->copy()->subYear();
        $previousYearIncome = $this->financeDailyTotalService->rangeTotals(
            $team,
            $previousYearFrom,
            $previousYearTo,
            $reportingCurrency,
        )['income'];

        $yearPercentageChange = $previousYearIncome > 0
            ? (($yearIncome - $previousYearIncome) / $previousYearIncome) * 100
            : 0;

        $selectedVat = $this->vatHaciendaCsvExportService->bookSummary(
            $teamId,
            $periodRange['from'],
            $periodRange['to'],
            $reportingCurrency,
        )['output_vat'];

        $previousYearPeriodFrom = $periodRange['from']->copy()->subYear();
        $previousYearPeriodTo = $periodRange['to']->copy()->subYear();
        $previousYearVat = $this->vatHaciendaCsvExportService->bookSummary(
            $teamId,
            $previousYearPeriodFrom,
            $previousYearPeriodTo,
            $reportingCurrency,
        )['output_vat'];
        $vatPercentageChange = $previousYearVat > 0
            ? (($selectedVat - $previousYearVat) / $previousYearVat) * 100
            : 0;

        $selectedVatLabel = $vatSelection['label'];
        $periodLabel = $vatSelection['label'];
        $vatYears = $vatSelection['years'];
        $vatYear = $vatSelection['year'];
        $vatPeriod = $vatSelection['period'];
        $vatMode = $vatSelection['mode'];

        return $dataTable->render('income.index', compact(
            'accounts',
            'periodIncome',
            'previousPeriodIncome',
            'percentageChange',
            'yearIncome',
            'previousYearIncome',
            'yearPercentageChange',
            'reportingCurrency',
            'selectedVat',
            'previousYearVat',
            'vatPercentageChange',
            'selectedVatLabel',
            'periodLabel',
            'vatYears',
            'vatYear',
            'vatPeriod',
            'vatMode',
        ));
    }

    public function exportHacienda(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Payment::class);

        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $request->integer('vat_year') ?: null,
            period: $request->string('vat_period')->toString() ?: null,
        );

        return $this->vatHaciendaCsvExportService->download(
            operation: 'sell',
            from: $vatSelection['range']['from'],
            to: $vatSelection['range']['to'],
            periodLabel: $vatSelection['label'],
            documentScope: 'invoices',
        );
    }

    public function exportCreditNotes(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Payment::class);

        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $request->integer('vat_year') ?: null,
            period: $request->string('vat_period')->toString() ?: null,
        );

        return $this->vatHaciendaCsvExportService->download(
            operation: 'sell',
            from: $vatSelection['range']['from'],
            to: $vatSelection['range']['to'],
            periodLabel: $vatSelection['label'],
            documentScope: 'credit_notes',
        );
    }

    public function exportHaciendaPreviousQuarter(): BinaryFileResponse
    {
        $this->authorize('viewAny', Payment::class);

        return $this->vatHaciendaCsvExportService->downloadPreviousQuarterZip();
    }
}
