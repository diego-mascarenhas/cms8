<?php

namespace App\DataTables;

use App\Models\Enterprise;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Support\DataTableFormatter;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class ServiceDataTable extends DataTable
{
    /** @var array<string, Enterprise|null> */
    private array $enterprisesByStripeCustomer = [];

    /**
     * Build the DataTable class.
     *
     * @param  QueryBuilder  $query  Results from query() method.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        $table = (new EloquentDataTable($query));

        // Add action column (blade view will handle policy-based permissions)
        $table = $table->addColumn('action', function ($service)
        {
            $linkedEnterprise = $this->enterpriseAlreadyLinkedToSubscription($service);
            $enterprise = $linkedEnterprise ?? $service->client;

            return view('service.action', [
                'id' => $service->id,
                'subscription_id' => $service->subscription_id,
                'enterpriseId' => $enterprise?->id,
                'enterpriseName' => $enterprise?->name,
                'subscriptionAlreadyLinked' => $linkedEnterprise !== null,
            ])->render();
        });

        return $table
            ->setRowId('id')
            ->rawColumns(['name', 'action', 'status', 'operation_type', 'enterprise_id', 'subscription'])
            ->addColumn('operation_type', function ($data)
            {
                if ($data->operation == 'buy')
                {
                    return '<span class="badge rounded-circle bg-danger" style="width:12px;height:12px;padding:0;display:inline-block;margin:0 auto;"></span>';
                } else
                {
                    return '<span class="badge rounded-circle bg-success" style="width:12px;height:12px;padding:0;display:inline-block;margin:0 auto;"></span>';
                }
            })
            ->editColumn('enterprise_id', function ($data)
            {
                if (! $data->client)
                {
                    return 'N/A';
                }

                return DataTableFormatter::showLink(
                    $data,
                    'service.show',
                    $data->client->name,
                    'view',
                    [$data->id],
                    'fw-medium text-body',
                );
            })
            ->filterColumn('enterprise_id', function ($query, $keyword)
            {
                $query->whereHas('client', function ($q) use ($keyword)
                {
                    $q->whereRaw('name LIKE ?', ["%{$keyword}%"]);
                });
            })
            ->editColumn('category_id', function ($data)
            {
                return $data->category?->name ?? '—';
            })
            ->filterColumn('category_id', function ($query, $keyword)
            {
                $query->whereHas('category', function ($q) use ($keyword)
                {
                    $q->whereRaw('name LIKE ?', ["%{$keyword}%"]);
                });
            })
            ->addColumn('subscription', function ($data)
            {
                $sync = $data->serviceSync;
                if ($sync === null)
                {
                    return '<span class="text-muted">Sin suscripción</span>';
                }

                $name = e($sync->clientFacingName());

                return '<span class="d-inline-block text-truncate" style="max-width:16rem" title="'.$name.'">'.$name.'</span>';
            })
            ->filterColumn('subscription', function ($query, $keyword)
            {
                $query->where(function ($builder) use ($keyword)
                {
                    if (str_contains(mb_strtolower($keyword), 'sin suscrip'))
                    {
                        $builder->orWhereNull('services.subscription_id');
                    }

                    $builder->orWhereHas('serviceSync', function ($sync) use ($keyword)
                    {
                        $like = '%'.$keyword.'%';
                        if (DB::getDriverName() === 'pgsql')
                        {
                            $sync->where('plan_name', 'ilike', $like)
                                ->orWhere('stripe_id', 'ilike', $like);
                        } else
                        {
                            $sync->where('plan_name', 'like', $like)
                                ->orWhere('stripe_id', 'like', $like);
                        }
                    });
                });
            })
            ->orderColumn('category_id', function ($query, $direction)
            {
                $query->leftJoin('categories', 'services.category_id', '=', 'categories.id')
                    ->orderBy('categories.name', $direction)
                    ->select('services.*');
            })
            ->filterColumn('metadata_search', function ($query, $keyword)
            {
                $driver = DB::getDriverName();

                if ($driver === 'pgsql')
                {
                    $query->whereRaw('CAST(services.data AS TEXT) ILIKE ?', ["%{$keyword}%"]);
                } elseif ($driver === 'sqlite')
                {
                    $query->whereRaw('CAST(services.data AS TEXT) LIKE ?', ["%{$keyword}%"]);
                } else
                {
                    $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(services.data, '$')) LIKE ?", ["%{$keyword}%"]);
                }
            })
            ->filterColumn('calculated_price', function ($query, $keyword)
            {
                $query->whereRaw('CAST(services.price AS TEXT) LIKE ?', ["%{$keyword}%"]);
            })
            ->filterColumn('description', function ($query, $keyword)
            {
                if (DB::getDriverName() === 'pgsql')
                {
                    $query->whereRaw('services.description ILIKE ?', ["%{$keyword}%"]);
                } else
                {
                    $query->whereRaw('services.description LIKE ?', ["%{$keyword}%"]);
                }
            })
            ->editColumn('next_billing', function ($data)
            {
                return $data->next_billing ? $data->next_billing->format('d-m-Y') : '-';
            })
            ->orderColumn('next_billing', function ($query, $direction)
            {
                $direction = strtolower((string) $direction) === 'desc' ? 'desc' : 'asc';

                if (DB::getDriverName() === 'pgsql')
                {
                    $query->orderByRaw("services.next_billing {$direction} NULLS LAST");
                } else
                {
                    $query->orderByRaw('CASE WHEN services.next_billing IS NULL THEN 1 ELSE 0 END')
                        ->orderBy('services.next_billing', $direction);
                }
            })
            ->addColumn('calculated_price', function ($data)
            {
                $currencyCode = 'USD';

                if ($data->currency)
                {
                    $currencyCode = $data->currency->code ?? 'USD';
                }

                return $currencyCode.' '.number_format($data->calculated_price, 2, ',', '.');
            })
            ->editColumn('status', function ($data)
            {
                return $data->status_label;
            })
            ->orderColumn('status', function ($query, $direction)
            {
                // Custom ordering: 7, 5, 3, 2, 6, 8, 4, 1
                $orderMap = 'CASE
					WHEN status = 7 THEN 1
					WHEN status = 5 THEN 2
					WHEN status = 3 THEN 3
					WHEN status = 2 THEN 4
					WHEN status = 6 THEN 5
					WHEN status = 8 THEN 6
					WHEN status = 4 THEN 7
					WHEN status = 1 THEN 8
					ELSE 999 END';

                $query->orderByRaw("$orderMap $direction");
            });
    }

    private function enterpriseAlreadyLinkedToSubscription(Service $service): ?Enterprise
    {
        $sync = $service->serviceSync;
        if (! $sync instanceof ServiceSync || ! filled($sync->customer_id) || $sync->team_id === null)
        {
            return null;
        }

        $key = $sync->team_id.'|'.$sync->customer_id;
        if (! array_key_exists($key, $this->enterprisesByStripeCustomer))
        {
            $this->enterprisesByStripeCustomer[$key] = Enterprise::query()
                ->where('team_id', $sync->team_id)
                ->where('code', $sync->customer_id)
                ->whereNull('deleted_at')
                ->first();
        }

        return $this->enterprisesByStripeCustomer[$key];
    }

    public function query(Service $model): QueryBuilder
    {
        $user = Auth::user();

        if (! $user || ! $user->currentTeam)
        {
            return $model->newQuery()->whereRaw('1 = 0');
        }

        $driver = DB::getDriverName();

        $query = $model->newQuery()
            ->select('services.*')
            ->when(in_array($driver, ['pgsql', 'sqlite'], true), function ($q)
            {
                $q->selectRaw('CAST(services.data AS TEXT) as metadata_search');
            })
            ->when(! in_array($driver, ['pgsql', 'sqlite'], true), function ($q)
            {
                $q->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(services.data, '$')) as metadata_search");
            })
            ->with([
                'client',
                'category',
                'currency',
                'serviceSync',
            ])
            ->whereHas('client', function ($query) use ($user)
            {
                $query->where('team_id', $user->currentTeam->id);
            });

        if ($user->hasRole('collaborator'))
        {
            $query->where('responsible_id', $user->id);
        }

        $defaultStatusFilter = $user->actsAsClientOnTeam($user->currentTeam) ? 'all' : '4';
        $statusFilter = request()->input('status_filter', $defaultStatusFilter);
        if ((string) $statusFilter !== 'all')
        {
            $query->where('services.status', (int) $statusFilter);
        }

        $subscriptionFilter = (string) request()->input('subscription_filter', '');
        if ($subscriptionFilter === 'linked')
        {
            $query->whereNotNull('services.subscription_id');
        } elseif ($subscriptionFilter === 'unlinked')
        {
            $query->whereNull('services.subscription_id');
        }

        return $query;
    }

    public function html(): HtmlBuilder
    {
        $statusLabel = e(__('Status'));
        $allLabel = e(__('All'));
        $subscriptionLabel = e('Suscripción');
        $user = Auth::user();
        $defaultStatusFilter = ($user && $user->actsAsClientOnTeam($user->currentTeam)) ? 'all' : '4';
        $allSelected = $defaultStatusFilter === 'all' ? ' selected' : '';
        $activeSelected = $defaultStatusFilter === '4' ? ' selected' : '';
        $initComplete = "function () {
    var api = this.api();
    var f = jQuery('#service-table_filter');
    if (! f.length) { return; }
    f.addClass('d-flex flex-wrap align-items-center justify-content-between column-gap-3 row-gap-2');
    if (! jQuery('#service-filter-status').length) {
        f.prepend(
            '<div id=\"service-table-filters\" class=\"d-flex flex-wrap align-items-center gap-3 text-start\">' +
            '<div class=\"d-inline-flex align-items-center gap-1\">' +
            '<label for=\"service-filter-status\" class=\"form-label mb-0 text-nowrap small\">{$statusLabel}</label>' +
            '<div class=\"position-relative\" style=\"width:11rem\"><select id=\"service-filter-status\" class=\"form-select form-select-sm\">' +
            '<option value=\"all\"{$allSelected}>{$allLabel}</option>' +
            '<option value=\"1\">Suspendido</option>' +
            '<option value=\"2\">Suspender</option>' +
            '<option value=\"3\">Activar</option>' +
            '<option value=\"4\"{$activeSelected}>Activo</option>' +
            '<option value=\"5\">Migrar</option>' +
            '<option value=\"6\">Migrando</option>' +
            '<option value=\"7\">Delegar</option>' +
            '<option value=\"8\">Analizar</option>' +
            '</select></div></div>' +
            '<div class=\"d-inline-flex align-items-center gap-1\">' +
            '<label for=\"service-filter-subscription\" class=\"form-label mb-0 text-nowrap small\">{$subscriptionLabel}</label>' +
            '<div class=\"position-relative\" style=\"width:12rem\"><select id=\"service-filter-subscription\" class=\"form-select form-select-sm\">' +
            '<option value=\"\">Todas</option>' +
            '<option value=\"linked\">Con suscripción</option>' +
            '<option value=\"unlinked\">Sin suscripción</option>' +
            '</select></div></div></div>'
        );
    }
    f.find('input[type=\"search\"]').closest('label').addClass('ms-auto mb-0 flex-shrink-0 text-nowrap');
    var serviceFilters = jQuery('#service-filter-status, #service-filter-subscription');
    serviceFilters.off('change.serviceFilters').on('change.serviceFilters', function () {
        api.ajax.reload();
    });
    if (jQuery.fn.select2) {
        serviceFilters.each(function () {
            var select = jQuery(this);
            if (select.hasClass('select2-hidden-accessible')) {
                return;
            }
            select.select2({
                width: '100%',
                minimumResultsForSearch: Infinity,
                dropdownAutoWidth: true,
                dropdownParent: select.parent()
            });
        });
    }
}";

        $columns = $this->getColumns();
        $nextBillingIndex = collect($columns)->search(
            fn (Column $column): bool => ($column->name ?? $column->data ?? null) === 'next_billing',
        );
        if ($nextBillingIndex === false)
        {
            $nextBillingIndex = 7;
        }

        return $this->builder()
            ->setTableId('service-table')
            ->columns($columns)
            ->minifiedAjax(
                '',
                "data.status_filter = (jQuery('#service-filter-status').val() || '{$defaultStatusFilter}'); data.subscription_filter = (jQuery('#service-filter-subscription').val() || '');",
            )
            ->dom('frtip')
            ->responsive(true)
            ->processing(true)
            ->serverSide(true)
            ->language(['url' => '/js/datatables/'.strtolower(substr((string) session()->get('locale', app()->getLocale()), 0, 2)).'.json'])
            ->orderBy((int) $nextBillingIndex, 'asc')
            ->pageLength(25)
            ->parameters([
                'initComplete' => $initComplete,
                'drawCallback' => "function () {
                    var f = jQuery('#service-table_filter');
                    f.addClass('d-flex flex-wrap align-items-center justify-content-between column-gap-3 row-gap-2');
                    f.find('label').addClass('ms-auto mb-0');
                }",
            ]);
    }

    public function getColumns(): array
    {
        return [
            Column::make('id')->hidden(),
            Column::make('metadata_search')->visible(false),
            Column::make('description')->visible(false),
            Column::computed('operation_type')->title('')->width(5)->className('text-center'),
            Column::make('enterprise_id')->title(__('Client')),
            Column::make('category_id')->title(__('Category')),
            Column::computed('subscription')
                ->title('Suscripción')
                ->searchable(true)
                ->orderable(false),
            Column::computed('calculated_price')->title(__('Price'))->className('text-center')->searchable(false)->orderable(false),
            Column::make('next_billing')->title(__('Próxima'))->className('text-center'),
            Column::make('status')->title(__('Status'))->className('text-center'),
            Column::computed('action')
                ->title(__('Actions'))
                ->width(20)
                ->className('text-center')
                ->addClass('min-desktop')
                ->exportable(false)
                ->printable(false)
                ->width(30),
        ];
    }

    protected function filename(): string
    {
        return 'Service_'.date('YmdHis');
    }
}
