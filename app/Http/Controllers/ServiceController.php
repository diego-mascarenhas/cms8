<?php

namespace App\Http\Controllers;

use App\DataTables\ServiceDataTable;
use App\Models\Currency;
use App\Models\Enterprise;
use App\Models\ExchangeRate;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Services\Finance\PaymentReportingCurrencyService;
use App\Services\Finance\ServiceCategoryOptionsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Log;

class ServiceController extends Controller
{
    /**
     * Constructor to authorize service permissions
     */
    public function __construct()
    {
        // Note: Manual authorization in each method due to non-standard route parameter names
        // Laravel's authorizeResource() expects {service} parameter, but routes use {id}
    }

    public function index(ServiceDataTable $dataTable)
    {
        $this->authorize('viewAny', Service::class);

        if (! auth()->user()->currentTeam)
        {
            return redirect()->route('error-without-team');
        }

        $teamId = auth()->user()->currentTeam->id;
        $reportingCurrency = app(PaymentReportingCurrencyService::class)->reportingCurrencyForTeam($teamId);

        $total_buy = $this->projectedAnnualTotal($teamId, 'buy', $reportingCurrency);
        $total_sell = $this->projectedAnnualTotal($teamId, 'sell', $reportingCurrency);

        // Calculate the total combined buy and sell amounts
        $total_combined = $total_buy + $total_sell;

        // Calculate percentages
        $percentage_buy = $total_combined > 0 ? ($total_buy / $total_combined) * 100 : 0;
        $percentage_sell = $total_combined > 0 ? ($total_sell / $total_combined) * 100 : 0;

        // Calculate the total profit and the profit percentage
        $total_profit = $total_sell - $total_buy;
        $percentage_profit = $total_combined > 0 ? ($total_profit / $total_combined) * 100 : 0;

        // Calculate pending and active services (filtered by team)
        $pendingStatuses = [2, 3];
        $pending_value = $this->projectedAnnualTotal($teamId, 'sell', $reportingCurrency, $pendingStatuses)
            - $this->projectedAnnualTotal($teamId, 'buy', $reportingCurrency, $pendingStatuses);

        $pending_services = Service::whereHas('enterprise', function ($query) use ($teamId)
        {
            $query->where('team_id', $teamId);
        })->whereIn('status', $pendingStatuses)->count();

        $active_services = Service::whereHas('enterprise', function ($query) use ($teamId)
        {
            $query->where('team_id', $teamId);
        })->where('status', '>=', 4)->count();

        $total_services = $pending_services + $active_services;
        $percentage_pending = $total_services > 0 ? ($pending_services / $total_services) * 100 : 0;

        return $dataTable->render('service.index', compact(
            'total_buy',
            'total_sell',
            'percentage_buy',
            'percentage_sell',
            'total_profit',
            'percentage_profit',
            'pending_services',
            'pending_value',
            'percentage_pending',
            'reportingCurrency',
        ));
    }

    /**
     * Annual run-rate in the team's reporting currency.
     * Monthly prices count twelve times. Any other frequency is spread across the year.
     */
    private function projectedAnnualTotal(int $teamId, string $operation, string $reportingCurrency, array $statuses = []): float
    {
        return $this->convertToReportingCurrency(
            $this->projectedAnnualTotalsByCurrency($teamId, $operation, $statuses),
            $reportingCurrency,
        );
    }

    /**
     * @param  array<string, float>  $amountsByCurrency
     */
    private function convertToReportingCurrency(array $amountsByCurrency, string $reportingCurrency): float
    {
        $reportingCurrency = strtoupper(trim($reportingCurrency));
        $total = 0.0;

        foreach ($amountsByCurrency as $currency => $amount)
        {
            $currency = strtoupper(trim((string) $currency));
            $amount = (float) $amount;

            if ($currency === '' || $amount == 0.0)
            {
                continue;
            }

            if ($currency === $reportingCurrency)
            {
                $total += $amount;

                continue;
            }

            $converted = ExchangeRate::convert($amount, $currency, $reportingCurrency);

            if ($converted === null)
            {
                continue;
            }

            $total += $converted;
        }

        return round($total, 2);
    }

    /**
     * Active services, net of discount, as a yearly average in each service currency.
     * Services without a currency are left out. They are not assumed to be euros.
     *
     * @param  list<int>  $statuses
     * @return array<string, float>
     */
    private function projectedAnnualTotalsByCurrency(int $teamId, string $operation, array $statuses = []): array
    {
        $driver = DB::getDriverName();
        $categoryPrice = match ($driver)
        {
            'pgsql' => "CASE WHEN COALESCE(categories.data->>'price', '') ~ '^[0-9]+(\\.[0-9]+)?$' THEN (categories.data->>'price')::numeric ELSE 0 END",
            'sqlite' => "COALESCE(CAST(json_extract(categories.data, '$.price') AS REAL), 0)",
            default => "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(categories.data, '$.price')) AS DECIMAL(12,2)), 0)",
        };
        $categoryDiscount = match ($driver)
        {
            'pgsql' => "CASE WHEN COALESCE(categories.data->>'discount', '') ~ '^[0-9]+(\\.[0-9]+)?$' THEN (categories.data->>'discount')::numeric ELSE 0 END",
            'sqlite' => "COALESCE(CAST(json_extract(categories.data, '$.discount') AS REAL), 0)",
            default => "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(categories.data, '$.discount')) AS DECIMAL(12,2)), 0)",
        };
        $categoryFrequency = match ($driver)
        {
            'pgsql' => "CASE WHEN COALESCE(categories.data->>'frequency', '') ~ '^[0-9]+$' THEN (categories.data->>'frequency')::numeric ELSE 1 END",
            'sqlite' => "COALESCE(CAST(json_extract(categories.data, '$.frequency') AS REAL), 1)",
            default => "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(categories.data, '$.frequency')) AS DECIMAL(12,2)), 1)",
        };

        $basePrice = "CASE WHEN services.price IS NOT NULL AND services.price <> 0 THEN services.price ELSE {$categoryPrice} END";
        $discount = "CASE WHEN services.price IS NOT NULL AND services.price <> 0 THEN COALESCE(services.discount, 0) ELSE {$categoryDiscount} END";
        $frequency = "CASE WHEN services.price IS NOT NULL AND services.price <> 0 THEN COALESCE(services.frequency, 1) ELSE {$categoryFrequency} END";
        $safeFrequency = "CASE WHEN ({$frequency}) <= 0 THEN 1 ELSE ({$frequency}) END";
        $annual = "(({$basePrice}) - (({$basePrice}) * ({$discount}) / 100.0)) * 12.0 / ({$safeFrequency})";

        $query = Service::query()
            ->leftJoin('categories', 'services.category_id', '=', 'categories.id')
            ->leftJoin('currencies', 'services.currency_id', '=', 'currencies.id')
            ->whereHas('enterprise', function ($builder) use ($teamId)
            {
                $builder->where('team_id', $teamId);
            })
            ->when($statuses === [], function ($builder)
            {
                $builder->where('services.status', '>=', 4);
            }, function ($builder) use ($statuses)
            {
                $builder->whereIn('services.status', $statuses);
            })
            ->whereNotNull('currencies.code')
            ->where(function ($builder)
            {
                $builder->whereNull('categories.id')
                    ->orWhereNull('categories.deleted_at');
            });

        if (Schema::hasColumn('categories', 'operation'))
        {
            $query->where('categories.operation', $operation);
        } else
        {
            $query->where('services.operation', $operation);
        }

        $totals = [];

        foreach ($query->select('currencies.code')->selectRaw('SUM('.$annual.') as projected')->groupBy('currencies.code')->get() as $row)
        {
            $code = strtoupper(trim((string) $row->code));

            if ($code === '')
            {
                continue;
            }

            $totals[$code] = (float) $row->projected;
        }

        return $totals;
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Service::class);

        $enterprise_id = $request->input('enterprise_id');
        $teamId = auth()->user()->currentTeam?->id;
        $categoryOptions = $teamId
            ? app(ServiceCategoryOptionsService::class)->optionsForServiceForm((int) $teamId)
            : [];
        $currencies = Currency::query()->active()->orderBy('code')->get(['id', 'code', 'name']);
        $subscriptionForm = $this->subscriptionFormData(
            old('enterprise_id', $enterprise_id),
            old('subscription_id'),
        );

        return view('service.form', compact('enterprise_id', 'categoryOptions', 'currencies', 'subscriptionForm'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Service::class);

        try
        {
            $this->normalizeServiceDates($request);
            $validator = \Validator::make($request->all(), $this->serviceRules());

            if ($validator->fails())
            {
                \Log::error('Service validation failed', [
                    'errors' => $validator->errors()->toArray(),
                    'input' => $request->all(),
                ]);

                return redirect()
                    ->back()
                    ->withErrors($validator)
                    ->withInput()
                    ->with('error', 'Validation failed: '.$validator->errors()->first());
            }

            $input = $request->all();
            $input['subscription_id'] = $request->filled('subscription_id') ? $request->input('subscription_id') : null;
            $input['category_id'] = $request->filled('category_id') ? (int) $request->input('category_id') : null;

            // For debugging
            \Log::info('Service data before creation', ['data' => $input]);

            // Format dates
            if (! empty($input['next_billing']))
            {
                $input['next_billing'] = \Carbon\Carbon::parse($input['next_billing']);
            }

            if (! empty($input['expires_at']))
            {
                $input['expires_at'] = \Carbon\Carbon::parse($input['expires_at']);
            }

            // Create the service
            $service = Service::create($input);
            \Log::info('Service created successfully', ['service_id' => $service->id]);
            $proforma = app(\App\Services\Finance\RecurringPurchaseProformaIssuer::class)->issueForService($service);

            return redirect()
                ->route('service.show', $service)
                ->with('success', $proforma !== null
                    ? 'Servicio guardado. La proforma del período quedó lista para reemplazarla por la factura.'
                    : 'Service created successfully');
        } catch (\Exception $e)
        {
            \Log::error('Error creating service', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'input' => $request->all(),
            ]);

            return redirect()
                ->back()
                ->withInput()
                ->with('error', 'Error creating service: '.$e->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $service = Service::with(['category', 'client', 'currency', 'domains.server'])->findOrFail($id);
        $this->authorize('view', $service);

        $currentUser = auth()->user();
        if ($currentUser && $currentUser->hasRole('collaborator') && $service->responsible_id !== $currentUser->id)
        {
            abort(403);
        }

        $proforma = \App\Models\Invoice::withoutGlobalScopes()
            ->with('items')
            ->where('source_provider', 'manual')
            ->where('status', 9)
            ->where('source_reference_id', 'like', \App\Services\Finance\RecurringPurchaseProformaIssuer::REFERENCE_PREFIX.$service->id.'-%')
            ->orderByDesc('date')
            ->first();

        $cpanelHosting = $service->domains
            ->first(fn ($domain) => $domain->server?->control_panel === 'cpanel');

        return view('service.show', compact('service', 'proforma', 'cpanelHosting'));
    }

    public function createProforma(string $id)
    {
        $service = Service::findOrFail($id);
        $this->authorize('update', $service);

        $invoice = app(\App\Services\Finance\RecurringPurchaseProformaIssuer::class)->createProformaAndAdvance($service);

        if ($invoice === null)
        {
            return redirect()
                ->route('service.show', $service)
                ->with('error', 'La próxima fecha de facturación todavía no venció.');
        }

        $service->refresh();

        return redirect()
            ->route('service.show', $service)
            ->with('success', 'Proforma creada. La próxima facturación pasó al '.$service->next_billing->format('d/m/Y').'.');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $data = Service::with('category')->findOrFail($id);
        $this->authorize('update', $data);
        $this->abortIfLinkedToSubscription($data);

        if (! $data)
        {
            return redirect()->route('app-service-list')->with('error', 'Service not found.');
        }

        $enterprise_id = $data->enterprise_id;
        $teamId = auth()->user()->currentTeam?->id;
        $categoryOptions = $teamId
            ? app(ServiceCategoryOptionsService::class)->optionsForServiceForm((int) $teamId)
            : [];
        $currencies = Currency::query()->active()->orderBy('code')->get(['id', 'code', 'name']);
        $subscriptionForm = $this->subscriptionFormData(
            old('enterprise_id', $enterprise_id),
            old('subscription_id', $data->subscription_id),
        );

        return view('service.form', compact('data', 'enterprise_id', 'categoryOptions', 'currencies', 'subscriptionForm'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $service = Service::findOrFail($id);
        $this->authorize('update', $service);
        $this->abortIfLinkedToSubscription($service);

        $this->normalizeServiceDates($request);
        $request->validate($this->serviceRules());

        $input = $request->all();
        $input['subscription_id'] = $request->filled('subscription_id') ? $request->input('subscription_id') : null;
        $input['category_id'] = $request->filled('category_id') ? (int) $request->input('category_id') : null;

        // Format dates
        if (! empty($input['next_billing']))
        {
            $input['next_billing'] = \Carbon\Carbon::parse($input['next_billing']);
        }

        if (! empty($input['expires_at']))
        {
            $input['expires_at'] = \Carbon\Carbon::parse($input['expires_at']);
        }

        // Update the service
        $service->update($input);
        $proforma = app(\App\Services\Finance\RecurringPurchaseProformaIssuer::class)->issueForService($service);

        return redirect()
            ->route('service.show', $service)
            ->with('success', $proforma !== null
                ? 'Servicio guardado. La proforma del período quedó lista para reemplazarla por la factura.'
                : 'Service updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $model = Service::findOrFail($id);
        $this->authorize('delete', $model);
        $this->abortIfOnlyServiceOnSubscription($model);

        $model->delete();

        return response()->json(['success' => 'The record has been deleted.'], 200);
    }

    private function abortIfLinkedToSubscription(Service $service): void
    {
        if ($service->subscription_id)
        {
            abort(403, 'Este servicio está vinculado a una suscripción.');
        }
    }

    private function abortIfOnlyServiceOnSubscription(Service $service): void
    {
        if (! $service->subscription_id)
        {
            return;
        }

        $siblings = Service::withoutGlobalScopes()
            ->where('subscription_id', $service->subscription_id)
            ->whereNull('deleted_at')
            ->count();

        if ($siblings > 1)
        {
            return;
        }

        abort(403, 'Este servicio está vinculado a una suscripción.');
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceRules(): array
    {
        return [
            'enterprise_id' => 'required|exists:enterprises,id',
            'subscription_id' => [
                'nullable',
                Rule::exists('service_syncs', 'id')->where(function ($query): void
                {
                    $teamId = auth()->user()?->currentTeam?->id;
                    if ($teamId)
                    {
                        $query->where('team_id', $teamId);
                    }
                }),
                function (string $attribute, mixed $value, \Closure $fail): void
                {
                    if ($value === null || $value === '')
                    {
                        return;
                    }

                    $enterprise = Enterprise::query()->find(request()->input('enterprise_id'));
                    $sync = ServiceSync::query()->with('services:id,enterprise_id,subscription_id')->find($value);
                    if (! $enterprise instanceof Enterprise || ! $sync instanceof ServiceSync)
                    {
                        return;
                    }

                    if (! $this->subscriptionBelongsToEnterprise($sync, $enterprise))
                    {
                        $fail('La suscripción no pertenece a la empresa elegida.');
                    }
                },
            ],
            'category_id' => ['nullable', 'required_if:operation,buy', 'exists:categories,id'],
            'operation' => 'required|in:buy,sell',
            'description' => 'nullable|string',
            'currency_id' => 'nullable|exists:currencies,id',
            'price' => ['nullable', 'required_if:operation,buy', 'numeric'],
            'discount' => 'nullable|numeric',
            'frequency' => ['nullable', 'required_if:operation,buy', 'integer', 'in:'.implode(',', array_keys(Service::frequencyOptions()))],
            'next_billing' => ['nullable', 'required_if:operation,buy', 'date'],
            'expires_at' => 'nullable|date',
            'status' => 'required|integer|in:1,2,3,4,5,6,7,8',
            'data' => 'nullable|array',
            'responsible_id' => 'nullable|exists:users,id',
        ];
    }

    private function normalizeServiceDates(Request $request): void
    {
        $request->merge([
            'next_billing' => $this->normalizeServiceDate($request->input('next_billing')),
            'expires_at' => $this->normalizeServiceDate($request->input('expires_at')),
        ]);
    }

    private function normalizeServiceDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '')
        {
            return null;
        }

        $value = trim($value);

        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $format)
        {
            try
            {
                $parsed = \Carbon\Carbon::createFromFormat('!'.$format, $value);
            } catch (\Throwable)
            {
                continue;
            }

            if ($parsed instanceof \Carbon\Carbon && $parsed->format($format) === $value)
            {
                return $parsed->toDateString();
            }
        }

        return $value;
    }

    public function projectBilling()
    {
        Log::info('Iniciando proyección de facturación');

        $services = Service::where('status', '>=', 4)->get();
        $currentDate = Carbon::now();
        $projectionMonths = 12;  // Número de meses para proyectar
        $projectionData = [];
        $totalEarnings = 0;
        $totalExpenses = 0;

        // Inicializar la estructura de datos, omitiendo el mes en curso
        for ($i = 1; $i <= $projectionMonths; $i++)
        {
            $month = $currentDate->copy()->addMonths($i)->format('F Y');
            $projectionData[$month] = [
                'earnings' => 0,
                'expenses' => 0,
            ];
        }

        // Calcular las fechas de facturación y los montos
        foreach ($services as $service)
        {
            $nextBillingDate = Carbon::parse($service->next_billing);

            if ($service->price !== null && $service->price != 0)
            {
                $basePrice = $service->price;
                $discount = $service->discount ?? 0;
                $frequency = $service->frequency;
            } else
            {
                $categoryData = is_array($service->category?->data) ? $service->category->data : [];
                $basePrice = $categoryData['price'] ?? 0;
                $discount = $categoryData['discount'] ?? 0;
                $frequency = $categoryData['frequency'] ?? 1;
            }

            // Calcular el precio después del descuento sin dividir por la frecuencia
            $priceAfterDiscount = $basePrice - ($basePrice * ($discount / 100));

            // Asegurarse de que la frecuencia sea un valor válido
            if (is_null($frequency) || $frequency <= 0)
            {
                Log::error('Frecuencia inválida', ['service_id' => $service->id, 'frequency' => $frequency]);

                continue;
            }

            // Asegurarse de que la fecha de próxima facturación es válida
            if (is_null($nextBillingDate) || $nextBillingDate->lessThan($currentDate))
            {
                Log::error('Fecha de próxima facturación inválida', ['service_id' => $service->id, 'next_billing' => $service->next_billing]);

                continue;
            }

            while ($nextBillingDate->lessThanOrEqualTo($currentDate->copy()->addMonths($projectionMonths)))
            {
                $month = $nextBillingDate->format('F Y');

                // Omitir el mes en curso
                if ($month === $currentDate->format('F Y'))
                {
                    $nextBillingDate->addMonths($frequency);

                    continue;
                }

                if (! isset($projectionData[$month]))
                {
                    $projectionData[$month] = [
                        'earnings' => 0,
                        'expenses' => 0,
                    ];
                }

                if ($service->operation == 'sell')
                {
                    $projectionData[$month]['earnings'] += $priceAfterDiscount;
                    $totalEarnings += $priceAfterDiscount;
                } elseif ($service->operation == 'buy')
                {
                    $projectionData[$month]['expenses'] += $priceAfterDiscount;
                    $totalExpenses += $priceAfterDiscount;
                }

                $nextBillingDate->addMonths($frequency);
            }
        }

        Log::info('Proyección completada', ['projection_data' => $projectionData]);

        return view('service.projection', compact('projectionData', 'totalEarnings', 'totalExpenses'));
    }

    /**
     * @return array{
     *     subscriptionChoices: Collection<int, array{id: int, customer_id: string, enterprise_ids: array<int, int>, label: string}>,
     *     enterpriseCodes: Collection<int|string, mixed>,
     *     visibleSubscriptionChoices: Collection<int, array{id: int, customer_id: string, enterprise_ids: array<int, int>, label: string}>
     * }
     */
    private function subscriptionFormData(mixed $enterpriseId, mixed $selectedSubscriptionId): array
    {
        $teamId = auth()->user()?->currentTeam?->id;
        $syncs = $teamId
            ? ServiceSync::query()
                ->where('team_id', $teamId)
                ->where('provider', 'stripe')
                ->with('services:id,enterprise_id,subscription_id')
                ->orderBy('customer_name')
                ->orderBy('plan_name')
                ->get()
            : collect();

        $choices = $syncs->map(function (ServiceSync $sync): array
        {
            return [
                'id' => (int) $sync->id,
                'customer_id' => (string) $sync->customer_id,
                'enterprise_ids' => $sync->services
                    ->pluck('enterprise_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all(),
                'label' => trim(($sync->customer_name ?: ($sync->customer_email ?: '—')).' — '.($sync->plan_name ?: '—').' ('.($sync->status ?? '—').')'),
            ];
        })->values();

        $enterpriseId = is_numeric($enterpriseId) ? (int) $enterpriseId : null;
        $codes = Enterprise::query()->pluck('code', 'id');
        $visible = $choices
            ->filter(fn (array $choice): bool => $this->subscriptionChoiceMatches($choice, $enterpriseId, $codes, $selectedSubscriptionId))
            ->values();

        return [
            'subscriptionChoices' => $choices,
            'enterpriseCodes' => $codes,
            'visibleSubscriptionChoices' => $visible,
        ];
    }

    /**
     * @param  array{id: int, customer_id: string, enterprise_ids: array<int, int>, label: string}  $choice
     * @param  Collection<int|string, mixed>  $codes
     */
    private function subscriptionChoiceMatches(array $choice, ?int $enterpriseId, Collection $codes, mixed $selectedSubscriptionId): bool
    {
        if ($selectedSubscriptionId !== null && $selectedSubscriptionId !== '' && (string) $choice['id'] === (string) $selectedSubscriptionId)
        {
            return true;
        }

        if ($enterpriseId === null)
        {
            return false;
        }

        $code = (string) ($codes[$enterpriseId] ?? '');
        if ($code !== '' && $choice['customer_id'] === $code)
        {
            return true;
        }

        return in_array($enterpriseId, $choice['enterprise_ids'], true);
    }

    private function subscriptionBelongsToEnterprise(ServiceSync $sync, Enterprise $enterprise): bool
    {
        $code = (string) $enterprise->code;
        if ($code !== '' && (string) $sync->customer_id === $code)
        {
            return true;
        }

        return $sync->services->contains(fn (Service $service): bool => (int) $service->enterprise_id === (int) $enterprise->id);
    }
}
