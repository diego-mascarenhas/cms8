<?php

namespace App\Http\Controllers;

use App\DataTables\ExpenseDataTable;
use App\Enums\TransactionType;
use App\Http\Requests\CheckExpenseDocumentDuplicateRequest;
use App\Http\Requests\DetectExpenseDocumentRequest;
use App\Http\Requests\StoreExpenseRequest;
use App\Http\Requests\StoreExpenseSupplierRequest;
use App\Http\Requests\SuggestExpenseCategoriesRequest;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Category;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentType;
use App\Services\ExpenseDocumentDetectionService;
use App\Services\ExpenseDuplicateDocumentService;
use App\Services\ExpenseSupplierService;
use App\Services\Finance\BankStatementReconcileService;
use App\Services\Finance\FinanceDailyTotalService;
use App\Services\Finance\InvoiceAnalyticsService;
use App\Services\Finance\ManualInvoiceDocumentService;
use App\Services\Finance\PaymentAccountCompatibilityService;
use App\Services\Finance\PaymentReportingCurrencyService;
use App\Services\Finance\ServiceCategoryOptionsService;
use App\Services\Finance\VatHaciendaCsvExportService;
use App\Services\Finance\VatReportingService;
use App\Support\ExpenseDocumentTypes;
use App\Support\InvoiceSettlementConverter;
use App\Support\SearchNormalizer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly PaymentAccountCompatibilityService $paymentAccountCompatibilityService,
        private readonly PaymentReportingCurrencyService $paymentReportingCurrencyService,
        private readonly VatReportingService $vatReportingService,
        private readonly VatHaciendaCsvExportService $vatHaciendaCsvExportService,
        private readonly InvoiceAnalyticsService $invoiceAnalyticsService,
        private readonly BankStatementReconcileService $bankStatementReconcileService,
        private readonly FinanceDailyTotalService $financeDailyTotalService,
    ) {}

    public function index(Request $request, ExpenseDataTable $dataTable)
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
        $periodExpense = $this->financeDailyTotalService->rangeTotals(
            $team,
            $periodRange['from'],
            $periodRange['to'],
            $reportingCurrency,
        )['expense'];
        $previousPeriodExpense = $this->financeDailyTotalService->rangeTotals(
            $team,
            $previousPeriodRange['from'],
            $previousPeriodRange['to'],
            $reportingCurrency,
        )['expense'];

        $percentageChange = $previousPeriodExpense > 0
            ? (($periodExpense - $previousPeriodExpense) / $previousPeriodExpense) * 100
            : 0;

        $yearFrom = Carbon::create($vatSelection['year'], 1, 1)->startOfDay();
        $yearTo = $vatSelection['year'] === (int) now()->year
            ? now()->endOfDay()
            : Carbon::create($vatSelection['year'], 12, 31)->endOfDay();

        $yearExpense = $this->financeDailyTotalService->rangeTotals(
            $team,
            $yearFrom,
            $yearTo,
            $reportingCurrency,
        )['expense'];

        $previousYearFrom = $yearFrom->copy()->subYear();
        $previousYearTo = $yearTo->copy()->subYear();
        $previousYearExpense = $this->financeDailyTotalService->rangeTotals(
            $team,
            $previousYearFrom,
            $previousYearTo,
            $reportingCurrency,
        )['expense'];

        $yearPercentageChange = $previousYearExpense > 0
            ? (($yearExpense - $previousYearExpense) / $previousYearExpense) * 100
            : 0;

        $selectedVat = $this->vatHaciendaCsvExportService->bookSummary(
            $teamId,
            $periodRange['from'],
            $periodRange['to'],
            $reportingCurrency,
        )['input_vat'];

        $previousYearPeriodFrom = $periodRange['from']->copy()->subYear();
        $previousYearPeriodTo = $periodRange['to']->copy()->subYear();
        $previousYearVat = $this->vatHaciendaCsvExportService->bookSummary(
            $teamId,
            $previousYearPeriodFrom,
            $previousYearPeriodTo,
            $reportingCurrency,
        )['input_vat'];
        $vatPercentageChange = $previousYearVat > 0
            ? (($selectedVat - $previousYearVat) / $previousYearVat) * 100
            : 0;

        $selectedVatLabel = $vatSelection['label'];
        $periodLabel = $vatSelection['label'];
        $vatYears = $vatSelection['years'];
        $vatYear = $vatSelection['year'];
        $vatPeriod = $vatSelection['period'];
        $vatMode = $vatSelection['mode'];

        return $dataTable->render('expense.index', compact(
            'accounts',
            'periodExpense',
            'previousPeriodExpense',
            'percentageChange',
            'yearExpense',
            'previousYearExpense',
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
            operation: 'buy',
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
            operation: 'buy',
            from: $vatSelection['range']['from'],
            to: $vatSelection['range']['to'],
            periodLabel: $vatSelection['label'],
            documentScope: 'credit_notes',
        );
    }

    public function create(): View
    {
        $this->authorize('create', Payment::class);

        return view('expense.create', $this->creationFormData());
    }

    public function edit(Request $request, Invoice $invoice): View
    {
        $this->resolveBuyInvoiceForCurrentTeam($request, $invoice);
        $this->authorize('view', $invoice);

        $invoice->load(['items.category:id,name']);
        $data = $this->creationFormData();
        $options = $data['expenseCategoryOptions'];

        foreach ($invoice->items as $item)
        {
            if ($item->category_id === null)
            {
                continue;
            }

            $alreadyListed = collect($options)->contains(
                fn (array $option): bool => (int) $option['id'] === (int) $item->category_id,
            );

            if ($alreadyListed)
            {
                continue;
            }

            $options[] = [
                'id' => (int) $item->category_id,
                'name' => (string) ($item->category?->name ?? 'Categoría'),
                'group' => null,
            ];
        }

        $data['expenseCategoryOptions'] = $options;
        $data['editingInvoice'] = $invoice;
        $data['documentFlow']['store_route'] = route('expense.update', $invoice);
        $data['documentFlow']['page_title'] = 'Editar proforma';
        $data['documentFlow']['subtitle'] = 'Sustituí el número y los importes por la factura del proveedor, y guardá el gasto.';
        $data['documentFlow']['submit_label'] = 'Guardar factura';
        $storedSupplierDocument = app(ManualInvoiceDocumentService::class)->storedRelativePath($invoice);
        $data['supplierDocumentName'] = is_string($storedSupplierDocument) ? basename($storedSupplierDocument) : '';

        return view('expense.create', $data);
    }

    public function categoryCharts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $request->integer('vat_year') ?: ($request->integer('year') ?: null),
            period: $request->string('vat_period')->toString() ?: null,
            teamId: $teamId,
        );
        $year = (int) $vatSelection['year'];
        $period = (string) $vatSelection['period'];
        $periodLabel = (string) $vatSelection['label'];
        $years = array_values(array_map('intval', $vatSelection['years']));
        $from = $vatSelection['range']['from']->copy()->startOfDay();
        $to = $vatSelection['range']['to']->copy()->endOfDay();
        $breakdown = $this->invoiceAnalyticsService->buildCategoryBreakdownForRange($teamId, $from, $to);

        return response()->json([
            'success' => true,
            'vat_year' => $year,
            'vat_period' => $period,
            'period_label' => $periodLabel,
            'years' => $years,
            'reporting_currency' => $breakdown['reporting_currency'],
            'income_categories' => $breakdown['income_categories'],
            'expense_categories' => $breakdown['expense_categories'],
        ]);
    }

    public function movements(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $operation = strtolower(trim((string) $request->query('operation', 'all')));
        $search = trim((string) $request->query('search', ''));
        $vatSelection = $this->vatReportingService->resolveSelectedPeriod(
            year: $request->integer('vat_year') ?: ($request->integer('year') ?: null),
            period: $request->string('vat_period')->toString() ?: null,
            teamId: $teamId,
        );
        $year = (int) $vatSelection['year'];
        $period = (string) $vatSelection['period'];
        $periodLabel = (string) $vatSelection['label'];
        $years = array_values(array_map('intval', $vatSelection['years']));
        $rangeFrom = $vatSelection['range']['from']->toDateString();
        $rangeTo = $vatSelection['range']['to']->toDateString();
        $categoryId = $request->filled('category_id') ? $request->integer('category_id') : null;
        $uncategorized = $request->boolean('uncategorized');
        $perPage = min(max($request->integer('per_page') ?: 25, 1), 100);
        $categories = app(ServiceCategoryOptionsService::class)->optionsForInvoiceLines($teamId);
        $reportingCurrency = $this->paymentReportingCurrencyService->reportingCurrencyForTeam($teamId);

        $query = InvoiceItem::query()
            ->select('invoice_items.*')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.team_id', $teamId)
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoices.operation', ['buy', 'sell'])
            ->whereNotIn('invoices.status', [4, 6])
            ->where('invoices.type_id', '!=', 2)
            ->where(function ($builder): void
            {
                $builder->whereNull('invoices.source_reference_id')
                    ->orWhere('invoices.source_reference_id', 'not like', 'cn_%');
            })
            ->whereDate('invoices.date', '>=', $rangeFrom)
            ->whereDate('invoices.date', '<=', $rangeTo)
            ->with([
                'category:id,name',
                'invoice:id,team_id,number,date,operation,enterprise_id,currency_id,source_reference_id',
                'invoice.enterprise:id,name',
                'invoice.currency:id,code',
                'invoice.stripeInvoiceSync',
                'invoice.payments.account.currency:id,code',
            ]);

        if (in_array($operation, ['buy', 'sell'], true))
        {
            $query->where('invoices.operation', $operation);
        }

        if ($uncategorized)
        {
            $query->whereNull('invoice_items.category_id');
        } elseif ($categoryId)
        {
            $query->where('invoice_items.category_id', $categoryId);
        }

        if ($search !== '')
        {
            $query->where(function ($builder) use ($search): void
            {
                SearchNormalizer::applyColumnsNavbarConditions($builder, ['description'], $search);
                $builder
                    ->orWhereHas('invoice', function ($invoiceQuery) use ($search): void
                    {
                        SearchNormalizer::applyColumnsNavbarConditions($invoiceQuery, ['number'], $search);
                    })
                    ->orWhereHas('invoice.enterprise', function ($enterpriseQuery) use ($search): void
                    {
                        SearchNormalizer::applyColumnsNavbarConditions($enterpriseQuery, ['name'], $search);
                    })
                    ->orWhereHas('category', function ($categoryQuery) use ($search): void
                    {
                        SearchNormalizer::applyColumnsNavbarConditions($categoryQuery, ['name'], $search);
                    });
            });
        }

        $paginator = $query
            ->orderByDesc('invoices.date')
            ->orderByDesc('invoice_items.id')
            ->paginate($perPage)
            ->withQueryString();

        $manualInvoiceDocumentService = app(ManualInvoiceDocumentService::class);
        $documentPresenceByInvoice = [];

        $rows = collect($paginator->items())->map(function (InvoiceItem $item) use ($reportingCurrency, $manualInvoiceDocumentService, &$documentPresenceByInvoice): array
        {
            $invoice = $item->invoice;
            $operationValue = (string) ($invoice?->operation ?? 'buy');
            $isIncome = $operationValue === 'sell';
            $amount = round((float) $item->total, 2);
            $currencyCode = strtoupper((string) ($invoice?->currency_code ?: 'EUR'));
            $reportingAmount = $this->convertMovementAmount(
                $amount,
                $currencyCode,
                $reportingCurrency,
                $invoice?->date,
                $invoice,
            );

            $hasDocument = false;

            if ($invoice instanceof Invoice && ! $isIncome)
            {
                $documentPresenceByInvoice[$invoice->id] ??= $manualInvoiceDocumentService->storedRelativePath($invoice) !== null;
                $hasDocument = $documentPresenceByInvoice[$invoice->id];
            }

            return [
                'id' => (int) $item->id,
                'has_document' => $hasDocument,
                'date' => filled($invoice?->date)
                    ? Carbon::parse($invoice->date)->format('Y-m-d')
                    : null,
                'operation' => $operationValue,
                'operation_label' => $isIncome ? 'Ingreso' : 'Gasto',
                'enterprise_id' => $invoice?->enterprise_id ? (int) $invoice->enterprise_id : null,
                'enterprise_name' => $invoice?->enterprise?->name,
                'invoice_id' => $invoice?->id,
                'invoice_number' => $invoice?->number,
                // Sell → Stripe hosted invoice; buy uses Axis /expense/edit/{id}.
                'invoice_url' => $isIncome ? $invoice?->stripeHostedInvoiceUrl() : null,
                'description' => $item->description,
                'category_id' => $item->category_id ? (int) $item->category_id : null,
                'category_name' => $item->category?->name,
                'amount' => $amount,
                'signed_amount' => $isIncome ? $amount : -$amount,
                'currency_code' => $currencyCode,
                'reporting_amount' => $reportingAmount,
                'reporting_currency' => $reportingCurrency,
            ];
        })->values();

        $team = $request->user()->currentTeam;
        $haciendaShareUrl = $team?->haciendaShareUrl($year, $period);

        return response()->json([
            'success' => true,
            'year' => $year,
            'vat_year' => $year,
            'vat_period' => $period,
            'period_label' => $periodLabel,
            'years' => $years,
            'operation' => in_array($operation, ['buy', 'sell'], true) ? $operation : 'all',
            'category_id' => $uncategorized ? 0 : $categoryId,
            'categories' => $categories,
            'reporting_currency' => $reportingCurrency,
            'hacienda_share_url' => $haciendaShareUrl,
            'data' => [
                'data' => $rows,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    private function convertMovementAmount(
        float $amount,
        string $fromCurrency,
        string $reportingCurrency,
        mixed $invoiceDate,
        ?Invoice $invoice = null,
    ): ?float {
        return InvoiceSettlementConverter::convert(
            $amount,
            $fromCurrency,
            $reportingCurrency,
            $invoiceDate,
            $invoice,
        );
    }

    public function form(): JsonResponse
    {
        $this->authorize('create', Payment::class);

        return response()->json($this->formPayload());
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(): array
    {
        $data = $this->creationFormData();

        return [
            'success' => true,
            'can_create_supplier' => auth()->user()->can('create', Enterprise::class),
            'document_types' => collect($data['documentTypes'])->map(function (string $label, string $key) use ($data): array
            {
                return [
                    'key' => $key,
                    'label' => $label,
                    'disabled' => in_array($key, $data['disabledDocumentTypes'], true),
                ];
            })->values(),
            'enterprises' => $data['enterprises']->map(function (Enterprise $enterprise): array
            {
                return [
                    'id' => (int) $enterprise->id,
                    'name' => (string) $enterprise->name,
                ];
            })->values(),
            'payment_accounts' => $data['paymentAccountOptions'],
            'payment_types' => $data['paymentTypes']->map(function (PaymentType $type): array
            {
                return [
                    'id' => (int) $type->id,
                    'name' => (string) ($type->display_name ?? $type->name),
                ];
            })->values(),
            'default_payment_type_id' => $data['defaultPaymentTypeId'],
            'default_payment_account_id' => $data['defaultPaymentAccountId'],
            'default_payment_account_source' => $data['defaultPaymentAccountSource'],
            'default_category_id' => $data['defaultCategoryId'],
            'default_category_name' => $data['defaultCategoryName'],
            'default_category_source' => $data['defaultCategorySource'],
            'currencies' => $data['currencies']->map(function (Currency $currency): array
            {
                return [
                    'id' => (int) $currency->id,
                    'code' => (string) $currency->code,
                    'name' => (string) $currency->name,
                    'symbol' => (string) $currency->symbol,
                ];
            })->values(),
            'countries' => $data['countries']->map(function (Country $country): array
            {
                return [
                    'id' => (int) $country->id,
                    'code' => (string) $country->code,
                    'name' => (string) $country->name,
                ];
            })->values(),
            'statuses' => collect($data['statusOptions'])->map(function (string $label, int $id): array
            {
                return [
                    'id' => $id,
                    'label' => $label,
                ];
            })->values(),
            'categories' => $data['expenseCategoryOptions'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function creationFormData(): array
    {
        $teamId = (int) auth()->user()->currentTeam->id;

        $enterprises = Enterprise::query()
            ->with([
                'type:id,name',
                'responsible:id,name,email',
                'contacts' => function ($query): void
                {
                    $query->select('contacts.id', 'contacts.name', 'contacts.surname', 'contacts.email');
                },
            ])
            ->orderBy('name')
            ->get(['id', 'name', 'type_id', 'responsible_id']);

        $paymentAccounts = PaymentAccount::withoutGlobalScopes()
            ->with(['currency', 'paymentTypes'])
            ->where('team_id', $teamId)
            ->where('status', 1)
            ->orderBy('name')
            ->get();

        $paymentTypesQuery = PaymentType::query()->orderBy('name');
        if (Schema::hasColumn('payment_types', 'is_active'))
        {
            $paymentTypesQuery->where('is_active', true);
        }
        $paymentTypes = $paymentTypesQuery->get(['id', 'name']);

        $preferredTypeId = $paymentTypes->firstWhere('id', 2)?->id
            ?? $paymentTypes->first()?->id;

        $currencies = Currency::query()
            ->active()
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'symbol']);

        $defaultCurrencyId = $currencies->firstWhere('code', 'EUR')?->id
            ?? $currencies->first()?->id;

        $lastPaymentAccountId = Payment::query()
            ->where('transaction_type', TransactionType::EXPENSE)
            ->whereNotNull('account_id')
            ->whereIn('account_id', $paymentAccounts->modelKeys())
            ->orderByDesc('id')
            ->value('account_id');

        [$defaultPaymentAccountId, $defaultPaymentTypeId, $defaultPaymentAccountSource] = $this->paymentAccountCompatibilityService->resolveDefaults(
            $paymentAccounts,
            $paymentTypes,
            $preferredTypeId ? (int) $preferredTypeId : null,
            $lastPaymentAccountId ? (int) $lastPaymentAccountId : null,
            $defaultCurrencyId ? (int) $defaultCurrencyId : null,
        );

        $paymentAccountOptions = $this->paymentAccountCompatibilityService->mapAccountsForFrontend($paymentAccounts);

        $countries = Country::query()
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $documentTypes = ExpenseDocumentTypes::LABELS;
        $disabledDocumentTypes = ExpenseDocumentTypes::DISABLED;

        $statusOptions = [
            1 => 'En proceso',
            2 => 'Aprobado',
            3 => 'Pendiente',
            4 => 'Rechazado',
        ];

        $expenseCategoryOptions = app(ServiceCategoryOptionsService::class)->optionsForInvoiceLines($teamId);
        [$defaultCategoryId, $defaultCategoryName, $defaultCategorySource] = $this->resolveDefaultCategory(
            $teamId,
            $expenseCategoryOptions,
        );
        $documentFlow = [
            'mode' => 'buy',
            'page_title' => 'Añadir gasto',
            'breadcrumb' => 'Gastos',
            'subtitle' => 'Registrar un nuevo gasto',
            'back_route' => route('expense.index'),
            'store_route' => route('expense.store'),
            'party_label' => 'Proveedor (*)',
            'party_placeholder' => 'Selecciona un proveedor',
            'create_party_label' => 'Crear proveedor',
            'create_party_modal_title' => 'Crear proveedor',
            'create_party_help' => 'Los datos fiscales se guardarán en el proveedor para futuras facturas.',
            'save_party_label' => 'Guardar proveedor',
            'remarks_label' => 'Comentario personal del gasto',
            'submit_label' => 'Guardar gasto',
            'account_hint' => 'antes de registrar el gasto.',
            'payments_overflow_suffix' => 'total del gasto.',
            'duplicate_message' => 'Este número de comprobante ya fue registrado para este proveedor.',
            'detect_document_url' => route('expense.detect-document'),
            'check_duplicate_url' => route('expense.check-document-duplicate'),
            'create_party_url' => route('expense.create-supplier'),
            'suggested_categories_url' => route('expense.suggested-categories'),
            'livewire_key' => 'expense-line-cat-mgr-services',
        ];

        return compact(
            'enterprises',
            'paymentAccounts',
            'paymentAccountOptions',
            'paymentTypes',
            'defaultPaymentTypeId',
            'defaultPaymentAccountId',
            'defaultPaymentAccountSource',
            'defaultCategoryId',
            'defaultCategoryName',
            'defaultCategorySource',
            'currencies',
            'countries',
            'documentTypes',
            'disabledDocumentTypes',
            'statusOptions',
            'expenseCategoryOptions',
            'documentFlow',
        );
    }

    /**
     * Prefer URL/request context category, then last categorized expense line.
     *
     * @param  list<array{id: int|string, name: string, group?: string|null}>  $categoryOptions
     * @return array{0: int|null, 1: string|null, 2: string}
     */
    private function resolveDefaultCategory(int $teamId, array $categoryOptions): array
    {
        $allowedIds = collect($categoryOptions)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();

        $contextCategoryId = request()->filled('category_id')
            ? (int) request('category_id')
            : null;

        $categoryName = function (int $categoryId) use ($categoryOptions): ?string
        {
            $fromOptions = collect($categoryOptions)->first(
                fn (array $option): bool => (int) $option['id'] === $categoryId,
            );

            if (is_array($fromOptions) && filled($fromOptions['name'] ?? null))
            {
                return (string) $fromOptions['name'];
            }

            $name = Category::query()->whereKey($categoryId)->value('name');

            return filled($name) ? (string) $name : null;
        };

        if ($contextCategoryId && in_array($contextCategoryId, $allowedIds, true))
        {
            return [$contextCategoryId, $categoryName($contextCategoryId), 'context'];
        }

        if ($allowedIds === [])
        {
            return [null, null, 'none'];
        }

        $lastItem = InvoiceItem::query()
            ->whereNotNull('category_id')
            ->whereIn('category_id', $allowedIds)
            ->whereHas('invoice', function ($query) use ($teamId): void
            {
                $query->withoutGlobalScopes()
                    ->where('team_id', $teamId)
                    ->where('operation', 'buy');
            })
            ->orderByDesc('id')
            ->with('category:id,name')
            ->first(['id', 'category_id']);

        if ($lastItem instanceof InvoiceItem && $lastItem->category_id)
        {
            $categoryId = (int) $lastItem->category_id;

            return [
                $categoryId,
                $lastItem->category?->name ?? $categoryName($categoryId),
                'last_item',
            ];
        }

        return [null, null, 'none'];
    }

    public function detectDocument(
        DetectExpenseDocumentRequest $request,
        ExpenseDocumentDetectionService $expenseDocumentDetectionService,
        ManualInvoiceDocumentService $manualInvoiceDocumentService,
    ): JsonResponse {
        $this->authorize('create', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $documentFile = $request->file('document_file');
        $pendingDocumentToken = $documentFile instanceof UploadedFile
            ? $manualInvoiceDocumentService->storePendingDocument($documentFile, $teamId)
            : null;
        $detectedData = $expenseDocumentDetectionService->detectFromUploadedFile(
            $documentFile,
            $teamId,
        );

        if ($documentFile instanceof UploadedFile)
        {
            $detectedData = array_merge(
                $detectedData,
                ExpenseDocumentDetectionService::documentKind(
                    $detectedData,
                    $documentFile->getClientOriginalName(),
                    $documentFile->getMimeType(),
                ),
            );
        }

        return response()->json([
            'success' => true,
            'data' => $detectedData,
            'pending_document_token' => $pendingDocumentToken,
        ]);
    }

    public function checkDocumentDuplicate(
        CheckExpenseDocumentDuplicateRequest $request,
        ExpenseDuplicateDocumentService $duplicateDocumentService,
    ): JsonResponse {
        $this->authorize('create', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $validated = $request->validated();
        $duplicateInvoice = $duplicateDocumentService->findDuplicate(
            $teamId,
            (int) $validated['enterprise_id'],
            (string) $validated['document_number'],
        );

        if (! $duplicateInvoice instanceof Invoice)
        {
            return response()->json([
                'duplicate' => false,
            ]);
        }

        return response()->json([
            'duplicate' => true,
            'invoice' => [
                'id' => $duplicateInvoice->id,
                'number' => $duplicateInvoice->number,
                'date' => filled($duplicateInvoice->date)
                    ? Carbon::parse($duplicateInvoice->date)->format('Y-m-d')
                    : null,
                'total_amount' => number_format((float) $duplicateInvoice->total_amount, 2, '.', ''),
            ],
            'message' => 'Este número de comprobante ya fue registrado para este proveedor.',
        ]);
    }

    public function createSupplier(
        StoreExpenseSupplierRequest $request,
        ExpenseSupplierService $expenseSupplierService,
    ): JsonResponse {
        $this->authorize('create', Enterprise::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $enterprise = $expenseSupplierService->createSupplier($teamId, $request->validated());

        return response()->json([
            'success' => true,
            'enterprise' => [
                'id' => $enterprise->id,
                'name' => $enterprise->name,
                'type_id' => $enterprise->type_id,
            ],
        ]);
    }

    public function suggestedCategories(SuggestExpenseCategoriesRequest $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $enterpriseId = (int) $request->validated('enterprise_id');

        $previousInvoice = Invoice::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('enterprise_id', $enterpriseId)
            ->where('operation', 'buy')
            ->whereHas('items', fn ($query) => $query->whereNotNull('category_id'))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first(['id', 'number', 'date']);

        if (! $previousInvoice instanceof Invoice)
        {
            $fallback = $this->resolveDefaultCategory(
                $teamId,
                app(ServiceCategoryOptionsService::class)->optionsForInvoiceLines($teamId),
            );

            return response()->json([
                'success' => true,
                'invoice' => null,
                'items' => $fallback[0]
                    ? [[
                        'category_id' => $fallback[0],
                        'category_name' => $fallback[1],
                        'description' => null,
                        'source' => $fallback[2],
                    ]]
                    : [],
            ]);
        }

        $items = InvoiceItem::query()
            ->with('category:id,name')
            ->where('invoice_id', $previousInvoice->id)
            ->orderBy('id')
            ->get(['id', 'invoice_id', 'category_id', 'description'])
            ->map(function (InvoiceItem $item): array
            {
                return [
                    'category_id' => $item->category_id ? (int) $item->category_id : null,
                    'category_name' => $item->category?->name,
                    'description' => (string) $item->description,
                    'source' => 'invoice',
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'invoice' => [
                'id' => $previousInvoice->id,
                'number' => $previousInvoice->number,
                'date' => filled($previousInvoice->date)
                    ? Carbon::parse($previousInvoice->date)->format('Y-m-d')
                    : null,
            ],
            'items' => $items,
        ]);
    }

    public function store(
        StoreExpenseRequest $request,
        ManualInvoiceDocumentService $manualInvoiceDocumentService,
    ): JsonResponse|RedirectResponse {
        $this->authorize('create', Payment::class);

        $teamId = (int) $request->user()->currentTeam->id;
        $validated = $request->validated();
        $result = $manualInvoiceDocumentService->store(
            $validated,
            $teamId,
            $request->file('document_file'),
            'buy',
            isset($validated['pending_document_token'])
                ? (string) $validated['pending_document_token']
                : null,
        );

        $message = $result['is_draft']
            ? 'Borrador de gasto guardado correctamente.'
            : (($validated['document_type'] ?? '') === 'credit_note'
                ? 'Nota de crédito guardada correctamente.'
                : 'Gasto guardado correctamente.');

        $reconcile = $this->attachExpenseToStatementLine(
            $result['invoice'],
            $validated,
            ! $result['is_draft'],
        );

        if ($reconcile['linked'] ?? false)
        {
            $message .= ' Movimiento del extracto asociado.';
        }

        if ($request->expectsJson())
        {
            return response()->json([
                'success' => true,
                'message' => $message,
                'is_draft' => $result['is_draft'],
                'invoice_id' => $result['invoice']?->id,
                'reconcile' => $reconcile,
            ]);
        }

        if (($reconcile['account_id'] ?? null) && ($reconcile['statement_id'] ?? null))
        {
            return redirect()
                ->route('payment-account.statements.reconcile', [
                    $reconcile['account_id'],
                    $reconcile['statement_id'],
                    'filter' => ($reconcile['linked'] ?? false) ? 'matched' : 'open',
                ])
                ->with('success', $message);
        }

        return redirect()->route('expense.index')->with('success', $message);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{
     *     linked: bool,
     *     account_id: int|null,
     *     statement_id: int|null,
     *     line_id: int|null,
     *     message?: string
     * }
     */
    private function attachExpenseToStatementLine(
        ?Invoice $invoice,
        array $validated,
        bool $shouldLink,
    ): array {
        $lineId = isset($validated['bank_statement_line_id'])
            ? (int) $validated['bank_statement_line_id']
            : 0;
        $statementId = isset($validated['bank_statement_id'])
            ? (int) $validated['bank_statement_id']
            : 0;

        if ($lineId <= 0)
        {
            return [
                'linked' => false,
                'account_id' => null,
                'statement_id' => null,
                'line_id' => null,
            ];
        }

        $line = BankStatementLine::query()
            ->with('statement')
            ->find($lineId);

        if (! $line instanceof BankStatementLine || ! $line->statement instanceof BankStatement)
        {
            return [
                'linked' => false,
                'account_id' => null,
                'statement_id' => $statementId ?: null,
                'line_id' => $lineId,
                'message' => 'No se encontró el movimiento del extracto.',
            ];
        }

        $statement = $line->statement;
        $accountId = (int) $statement->payment_account_id;

        if ($statementId > 0 && (int) $statement->id !== $statementId)
        {
            return [
                'linked' => false,
                'account_id' => $accountId ?: null,
                'statement_id' => (int) $statement->id,
                'line_id' => $lineId,
                'message' => 'El movimiento no pertenece al extracto indicado.',
            ];
        }

        if (! $shouldLink || ! $invoice instanceof Invoice || $accountId <= 0)
        {
            return [
                'linked' => false,
                'account_id' => $accountId ?: null,
                'statement_id' => (int) $statement->id,
                'line_id' => $lineId,
            ];
        }

        $account = PaymentAccount::query()->find($accountId);

        if (! $account instanceof PaymentAccount
            || (int) $account->team_id !== (int) $invoice->team_id)
        {
            return [
                'linked' => false,
                'account_id' => $accountId,
                'statement_id' => (int) $statement->id,
                'line_id' => $lineId,
                'message' => 'La cuenta del extracto no es válida.',
            ];
        }

        $lineAmount = abs(round((float) $line->amount, 2));
        $payment = Payment::withoutGlobalScopes()
            ->where('invoice_id', $invoice->id)
            ->where('account_id', $account->id)
            ->orderByDesc('id')
            ->get()
            ->first(function (Payment $candidate) use ($lineAmount): bool
            {
                return abs(round((float) $candidate->amount, 2) - $lineAmount) <= 0.05;
            });

        if (! $payment instanceof Payment)
        {
            $payment = Payment::withoutGlobalScopes()
                ->where('invoice_id', $invoice->id)
                ->where('account_id', $account->id)
                ->orderByDesc('id')
                ->first();
        }

        if (! $payment instanceof Payment)
        {
            return [
                'linked' => false,
                'account_id' => $accountId,
                'statement_id' => (int) $statement->id,
                'line_id' => $lineId,
                'message' => 'El gasto no tiene un pago en la cuenta del extracto para asociar.',
            ];
        }

        try
        {
            $this->bankStatementReconcileService->attachExistingPayment($line, $payment, $account);
        } catch (\RuntimeException $exception)
        {
            return [
                'linked' => false,
                'account_id' => $accountId,
                'statement_id' => (int) $statement->id,
                'line_id' => $lineId,
                'message' => $exception->getMessage(),
            ];
        }

        return [
            'linked' => true,
            'account_id' => $accountId,
            'statement_id' => (int) $statement->id,
            'line_id' => $lineId,
        ];
    }

    public function show(
        Request $request,
        Invoice $invoice,
        ManualInvoiceDocumentService $manualInvoiceDocumentService,
    ): JsonResponse {
        $this->resolveBuyInvoiceForCurrentTeam($request, $invoice);
        $this->authorize('view', $invoice);

        $invoice->load([
            'items' => fn ($query) => $query->orderBy('id'),
            'payments' => fn ($query) => $query
                ->withoutGlobalScopes()
                ->with('account:id,currency_id')
                ->orderBy('id'),
        ]);

        $metadata = $manualInvoiceDocumentService->storedMetadata($invoice);
        $storedDocument = $manualInvoiceDocumentService->storedRelativePath($invoice);
        $storedLines = $metadata['lines'];
        $useStoredLines = count($storedLines) === $invoice->items->count();

        $lines = $invoice->items->values()->map(function (InvoiceItem $item, int $index) use ($useStoredLines, $storedLines): array
        {
            $storedLine = $useStoredLines ? $storedLines[$index] : null;

            return [
                'concept' => (string) $item->description,
                'category_id' => $item->category_id ? (int) $item->category_id : null,
                'base_amount' => $storedLine['base_amount'] ?? round((float) $item->unit_price, 2),
                'vat_percent' => $storedLine['vat_percent'] ?? round((float) $item->tax_percentage, 2),
                'retention_percent' => $storedLine['retention_percent'] ?? 0.0,
                'allocation_percent' => $storedLine['allocation_percent'] ?? 100.0,
            ];
        })->all();

        $invoiceCurrencyId = $invoice->currency_id ? (int) $invoice->currency_id : null;
        $invoiceTotal = round((float) $invoice->total_amount, 2);

        $payments = $invoice->payments->map(function (Payment $payment) use ($invoiceCurrencyId, $invoiceTotal): array
        {
            $amount = round((float) $payment->amount, 2);
            $documentAmount = $payment->document_amount !== null
                ? round((float) $payment->document_amount, 2)
                : null;
            $exchangeRate = $payment->exchange_rate !== null
                ? (float) $payment->exchange_rate
                : null;

            $accountCurrencyId = $payment->account?->currency_id !== null
                ? (int) $payment->account->currency_id
                : null;
            $needsFx = $invoiceCurrencyId !== null
                && $accountCurrencyId !== null
                && $accountCurrencyId !== $invoiceCurrencyId;

            // Older bank-statement links stored only the account amount; derive FX for the editor.
            if ($needsFx && $documentAmount === null && $exchangeRate === null && $amount > 0 && $invoiceTotal > 0)
            {
                $documentAmount = $invoiceTotal;
                $exchangeRate = round($amount / $documentAmount, 6);
            }

            return [
                'id' => (int) $payment->id,
                'payment_date' => $payment->date?->format('Y-m-d'),
                'amount' => $amount,
                'document_amount' => $documentAmount,
                'exchange_rate' => $exchangeRate,
                'type_id' => $payment->type_id ? (int) $payment->type_id : null,
                'account_id' => $payment->account_id ? (int) $payment->account_id : null,
                'status' => (int) $payment->status,
            ];
        })->values()->all();

        return response()->json(array_merge($this->formPayload(), [
            'expense' => [
                'id' => (int) $invoice->id,
                'enterprise_id' => $invoice->enterprise_id ? (int) $invoice->enterprise_id : null,
                'document_number' => $invoice->number,
                'date' => filled($invoice->date) ? Carbon::parse($invoice->date)->format('Y-m-d') : null,
                'due_date' => filled($invoice->due_date) ? Carbon::parse($invoice->due_date)->format('Y-m-d') : null,
                'currency_id' => $invoice->currency_id ? (int) $invoice->currency_id : null,
                'document_type' => $metadata['document_type'],
                'remarks' => null,
                'tags' => $metadata['tags'],
                'cash_criteria' => $metadata['cash_criteria'],
                'is_investment' => $metadata['is_investment'],
                'total_amount' => round((float) $invoice->total_amount, 2),
                'balance' => round((float) $invoice->balance, 2),
                'lines' => $lines,
                'payments' => $payments,
                'has_document' => $storedDocument !== null,
                'document_name' => $storedDocument !== null ? basename($storedDocument) : null,
                'statement_siblings' => $this->statementSiblingInvoices($invoice),
            ],
        ]));
    }

    /**
     * Other invoices paid by the same bank statement line (multi-factura reconcile).
     *
     * @return list<array{id: int, number: string|null, amount: float}>
     */
    private function statementSiblingInvoices(Invoice $invoice): array
    {
        $prefixes = [];

        foreach ($invoice->payments as $payment)
        {
            $source = (string) ($payment->source_reference_id ?? '');

            if (! str_starts_with($source, 'statement-line:'))
            {
                continue;
            }

            $rest = substr($source, strlen('statement-line:'));
            $lineId = (int) strtok($rest, ':');

            if ($lineId > 0)
            {
                $prefixes[$lineId] = 'statement-line:'.$lineId;
            }
        }

        if ($prefixes === [])
        {
            return [];
        }

        $siblings = [];

        foreach ($prefixes as $prefix)
        {
            $linkedPayments = Payment::withoutGlobalScopes()
                ->with('invoice:id,number')
                ->where(function ($query) use ($prefix): void
                {
                    $query->where('source_reference_id', $prefix)
                        ->orWhere('source_reference_id', 'like', $prefix.':%');
                })
                ->orderBy('id')
                ->get();

            foreach ($linkedPayments as $linkedPayment)
            {
                $linkedInvoice = $linkedPayment->invoice;

                if (! $linkedInvoice instanceof Invoice || (int) $linkedInvoice->id === (int) $invoice->id)
                {
                    continue;
                }

                $siblings[(int) $linkedInvoice->id] = [
                    'id' => (int) $linkedInvoice->id,
                    'number' => $linkedInvoice->number,
                    'amount' => round((float) $linkedPayment->amount, 2),
                ];
            }
        }

        return array_values($siblings);
    }

    public function update(
        StoreExpenseRequest $request,
        Invoice $invoice,
        ManualInvoiceDocumentService $manualInvoiceDocumentService,
    ): JsonResponse|RedirectResponse {
        $this->resolveBuyInvoiceForCurrentTeam($request, $invoice);
        $this->authorize('create', Payment::class);

        $validated = $request->validated();
        $result = $manualInvoiceDocumentService->update(
            $invoice,
            $validated,
            $request->file('document_file'),
            isset($validated['pending_document_token'])
                ? (string) $validated['pending_document_token']
                : null,
        );

        app(\App\Services\Finance\RecurringPurchaseProformaIssuer::class)->syncAfterInvoice($result['invoice']);

        if (! $request->expectsJson())
        {
            return redirect()
                ->route('expense.index')
                ->with('success', 'Factura guardada correctamente.');
        }

        return response()->json([
            'success' => true,
            'message' => 'Gasto actualizado correctamente.',
            'invoice_id' => $result['invoice']->id,
        ]);
    }

    public function downloadDocument(
        Request $request,
        Invoice $invoice,
        ManualInvoiceDocumentService $manualInvoiceDocumentService,
    ): StreamedResponse {
        $this->resolveBuyInvoiceForCurrentTeam($request, $invoice);
        $this->authorize('view', $invoice);

        return $manualInvoiceDocumentService->documentResponse(
            $invoice,
            inline: ! $request->boolean('download'),
        );
    }

    private function resolveBuyInvoiceForCurrentTeam(Request $request, Invoice $invoice): void
    {
        $teamId = (int) ($request->user()?->currentTeam?->id ?? 0);

        abort_unless(
            $teamId > 0
                && (int) $invoice->team_id === $teamId
                && (string) $invoice->operation === 'buy',
            404,
        );
    }
}
