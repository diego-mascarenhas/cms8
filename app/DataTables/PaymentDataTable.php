<?php

namespace App\DataTables;

use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Services\Billing\MercadoPagoPaymentSyncSearch;
use App\Services\Finance\PaymentSummaryService;
use App\Support\DataTableFormatter;
use App\Support\PaymentTableAmountFormatter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

class PaymentDataTable extends DataTable
{
    protected ?int $accountId = null;

    public function forAccount(int $accountId): self
    {
        $this->accountId = $accountId;

        return $this;
    }

    /**
     * Build the DataTable class.
     *
     * @param  QueryBuilder  $query  Results from query() method.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        $table = (new EloquentDataTable($query))
            ->addColumn('action', 'payments.action')
            ->setRowId('id')
            ->rawColumns(['action', 'status', 'invoice_id', 'enterprise_id', 'account_id', 'transaction_indicator', 'amount', 'source_reference_id'])
            ->addColumn('transaction_indicator', function ($data)
            {
                return $data->transaction_type?->badge() ?? '';
            })
            ->editColumn('date', function ($data)
            {
                return Carbon::parse($data->date)->format('d/m/Y');
            })
            ->editColumn('invoice_id', function ($data)
            {
                return $this->invoiceHtml($data);
            })
            ->filterColumn('invoice_id', function ($query, $keyword)
            {
                $this->filterByInvoiceNumber($query, $keyword);
            })
            ->editColumn('enterprise_id', function ($data)
            {
                if (! $data->enterprise)
                {
                    return '<span class="text-muted">-</span>';
                }

                return DataTableFormatter::showLink(
                    $data->enterprise,
                    'client.show',
                    $data->enterprise->name,
                    'view',
                    [$data->enterprise->id],
                    'fw-medium text-body',
                );
            })
            ->filterColumn('enterprise_id', function ($query, $keyword)
            {
                $query->whereHas('enterprise', function ($q) use ($keyword)
                {
                    $q->whereRaw('name LIKE ?', ["%{$keyword}%"]);
                });
            })
            ->editColumn('account_id', function ($data)
            {
                $account = '<span class="text-muted">-</span>';

                if ($data->account)
                {
                    if (auth()->user()?->can('view', $data->account))
                    {
                        $account = '<a href="'.e(route('payment-account.show', $data->account)).'" class="text-body">'
                            .e($data->account->name)
                            .'</a>';
                    } else
                    {
                        $account = e($data->account->name);
                    }
                }

                if ($this->accountId !== null)
                {
                    return $account;
                }

                return '<div class="d-flex flex-column">'
                    .$account
                    .'<small class="text-muted">'.$this->invoiceHtml($data, true).'</small>'
                    .'</div>';
            })
            ->filterColumn('account_id', function ($query, $keyword)
            {
                $query->where(function ($inner) use ($keyword)
                {
                    $inner->whereHas('account', function ($accountQuery) use ($keyword)
                    {
                        $accountQuery->withoutGlobalScope('activeStatus')
                            ->whereRaw('name LIKE ?', ["%{$keyword}%"]);
                    });

                    if ($this->accountId === null)
                    {
                        $inner->orWhereHas('invoice', function ($invoiceQuery) use ($keyword)
                        {
                            $invoiceQuery->whereRaw('number LIKE ?', ["%{$keyword}%"]);
                        });
                    }
                });
            })
            ->editColumn('amount', function ($data)
            {
                return PaymentTableAmountFormatter::format(
                    (float) $data->amount,
                    $data->currency_code,
                );
            })
            ->editColumn('status', function ($data)
            {
                return $data->status_label;
            })
            ->editColumn('source_reference_id', function ($data): string
            {
                $reference = trim((string) $data->source_reference_id);

                return $reference !== '' ? e($reference) : '<span class="text-muted">—</span>';
            })
            ->filterColumn('source_reference_id', function ($query, $keyword): void
            {
                $like = '%'.addcslashes(trim((string) $keyword), '%_\\').'%';
                $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

                $query->where(function ($inner) use ($like, $operator): void
                {
                    $inner->where('payments.source_reference_id', $operator, $like)
                        ->orWhere('payments.remarks', $operator, $like);
                });
            });

        if ($this->accountId === null)
        {
            $table->with('mercadopago_matches', $this->unassignedMercadoPagoMatches());
        }

        return $table;
    }

    public function query(Payment $model): QueryBuilder
    {
        $query = $model
            ->newQuery()
            ->with([
                'enterprise',
                'invoice',
                'account' => fn ($query) => $query->withoutGlobalScope('activeStatus')->with('currency'),
            ]);

        if ($this->accountId !== null)
        {
            $query->where('account_id', $this->accountId);
        } else
        {
            $this->applyAccountFilter($query);
        }

        return app(PaymentSummaryService::class)->applyStatusFilter(
            $query,
            request()->input('status_filter'),
        );
    }

    public function html(): HtmlBuilder
    {
        $tableId = $this->accountId !== null
            ? 'payment-account-movements-table'
            : 'payment-table';

        $parameters = [
            'select' => false,
            'autoWidth' => false,
            'drawCallback' => 'function() {
					$("#'.$tableId.' tbody tr").css({
						"user-select": "none",
						"-webkit-user-select": "none",
						"-moz-user-select": "none",
						"-ms-user-select": "none"
					});
				}',
        ];

        if ($this->accountId === null)
        {
            $parameters['initComplete'] = "function () {
    var api = this.api();
    var f = jQuery('#payment-table_filter');
    var wrapper = document.getElementById('payment-table-filters');
    if (! f.length || ! wrapper) { return; }
    f.addClass('d-flex flex-wrap align-items-center justify-content-between column-gap-3 row-gap-2');
    f.prepend(wrapper);
    wrapper.classList.remove('d-none');
    f.children('label').addClass('ms-auto mb-0');
    jQuery('#payment-account-filter, #payment-status-filter').off('change.paymentFilters').on('change.paymentFilters', function () {
        api.ajax.reload();
    });
}";
            $parameters['drawCallback'] = 'function() {
                    var f = jQuery("#payment-table_filter");
                    f.addClass("d-flex flex-wrap align-items-center justify-content-between column-gap-3 row-gap-2");
                    f.children("label").addClass("ms-auto mb-0");
					$("#'.$tableId.' tbody tr").css({
						"user-select": "none",
						"-webkit-user-select": "none",
						"-moz-user-select": "none",
						"-ms-user-select": "none"
					});
				}';
        }

        $builder = $this
            ->builder()
            ->setTableId($tableId)
            ->columns($this->getColumns())
            ->dom('frtip')
            ->orderBy(2, 'desc')
            ->responsive(true)
            ->processing(true)
            ->serverSide(true)
            ->pageLength(25)
            ->language(['url' => '/js/datatables/'.strtolower(substr((string) session()->get('locale', app()->getLocale()), 0, 2)).'.json'])
            ->parameters($parameters);

        if ($this->accountId !== null)
        {
            return $builder->minifiedAjax();
        }

        return $builder->minifiedAjax(
            '',
            "data.status_filter = ($('#payment-status-filter').val() || 'all');"
            ." data.account_filter = ($('#payment-account-filter').val() || 'all');",
        );
    }

    public function getColumns(): array
    {
        $columns = [
            Column::make('id')->hidden(),
            Column::computed('transaction_indicator')
                ->title('')
                ->addClass('all')
                ->width(30)
                ->searchable(false)
                ->orderable(false)
                ->className('text-center'),
            Column::make('date')
                ->title(__('Date'))
                ->addClass('min-tablet')
                ->className('text-center'),
        ];

        if ($this->accountId !== null)
        {
            $columns[] = Column::make('invoice_id')
                ->title(__('Invoice'))
                ->addClass('min-tablet')
                ->className('text-center');
        }

        $columns[] = Column::make('enterprise_id')
            ->title(__('Enterprise'))
            ->addClass('all')
            ->searchable(true)
            ->orderable(false);

        if ($this->accountId === null)
        {
            $columns[] = Column::make('account_id')
                ->title(__('Account'))
                ->addClass('all');
        }

        $columns[] = Column::make('source_reference_id')
            ->title(__('payment_sync.mercadopago.columns.reference'))
            ->addClass('min-desktop')
            ->orderable(false);
        $columns[] = Column::make('amount')
            ->title(__('Amount'))
            ->addClass('min-tablet')
            ->className('text-end');
        $columns[] = Column::make('status')
            ->title(__('Status'))
            ->addClass('min-phone')
            ->className('text-center');

        return $columns;
    }

    protected function filename(): string
    {
        return 'Payment_'.date('YmdHis');
    }

    /**
     * @param  QueryBuilder<Payment>  $query
     */
    private function applyAccountFilter(QueryBuilder $query): void
    {
        $accountFilter = trim((string) request()->input('account_filter', 'all'));

        if ($accountFilter === '' || $accountFilter === 'all' || ! ctype_digit($accountFilter))
        {
            return;
        }

        $accountId = (int) $accountFilter;
        $accountExists = PaymentAccount::query()
            ->whereKey($accountId)
            ->exists();

        if ($accountExists)
        {
            $query->where('account_id', $accountId);
        }
    }

    /**
     * @return list<array{id: int, text: string, assign_url: string}>
     */
    private function unassignedMercadoPagoMatches(): array
    {
        $keyword = trim((string) data_get(request()->input('search'), 'value', ''));
        $teamId = (int) (auth()->user()->currentTeam->id ?? 0);
        if ($keyword === '' || $teamId <= 0)
        {
            return [];
        }

        return app(MercadoPagoPaymentSyncSearch::class)
            ->search($teamId, $keyword, pendingOnly: true)
            ->map(fn ($sync): array => app(MercadoPagoPaymentSyncSearch::class)->option($sync))
            ->values()
            ->all();
    }

    private function invoiceHtml(Payment $payment, bool $muted = false): string
    {
        $linkClass = $muted ? 'text-muted' : 'text-body';

        if ($payment->invoice)
        {
            return '<a href="'.e(route('invoice.show', $payment->invoice->id)).'" class="'.$linkClass.'">'.e($payment->invoice->number).'</a>';
        }

        $user = auth()->user();
        if ($user && $user->hasAnyRole(['admin', 'collaborator']))
        {
            return '<a href="'.e(route('payments.link-invoice', $payment->id)).'" class="'.$linkClass.'" title="'.e(__('payment_invoice.link.action_title')).'">'
                .'<i class="ti ti-link ti-sm"></i>'
                .'</a>';
        }

        return '<span class="text-muted">-</span>';
    }

    /**
     * @param  QueryBuilder<Payment>  $query
     */
    private function filterByInvoiceNumber(QueryBuilder $query, mixed $keyword): void
    {
        $query->whereHas('invoice', function ($invoiceQuery) use ($keyword)
        {
            $invoiceQuery->whereRaw('number LIKE ?', ["%{$keyword}%"]);
        });
    }
}
