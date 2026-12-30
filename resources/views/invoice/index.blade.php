@extends('layouts/layoutMaster')

@section('title', 'Invoices')

@section('vendor-style')
<link rel="stylesheet" href="{{asset('assets/vendor/libs/flatpickr/flatpickr.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css')}}">
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css')}}">
<link rel="stylesheet" href="{{asset('assets/vendor/libs/select2/select2.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/@form-validation/umd/styles/index.min.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/animate-css/animate.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/sweetalert2/sweetalert2.css')}}" />

<link rel="stylesheet" href="{{asset('assets/vendor/libs/toastr/toastr.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/animate-css/animate.css')}}" />
@endsection

@section('vendor-script')
<script src="{{asset('assets/vendor/libs/flatpickr/flatpickr.js')}}"></script>
<script src="{{asset('assets/vendor/libs/moment/moment.js')}}"></script>
<script src="{{asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js')}}"></script>
<script src="{{asset('assets/vendor/libs/select2/select2.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/bundle/popular.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/plugin-bootstrap5/index.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/plugin-auto-focus/index.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/cleavejs/cleave.js')}}"></script>
<script src="{{asset('assets/vendor/libs/cleavejs/cleave-phone.js')}}"></script>
<script src="{{asset('assets/vendor/libs/sweetalert2/sweetalert2.js')}}"></script>

<script src="{{asset('assets/vendor/libs/toastr/toastr.js')}}"></script>
@endsection

@section('page-script')
<script src="{{asset('assets/js/ui-toasts.js')}}"></script>
<script>
    window.invoiceSummaryFilter = @json($initialSummaryFilter ?? \App\Services\Finance\InvoiceSummaryService::DEFAULT_LIST_FILTER);
    window.invoiceOperationFilter = @json($initialOperationFilter ?? 'all');
    window.invoiceListSearch = @json($initialInvoiceSearch ?? '');
    window.stampInvoiceListLinks = function () {
        var params = new URLSearchParams();
        var summary = window.invoiceSummaryFilter || 'all';
        if (summary && summary !== 'all') {
            params.set('summary_filter', summary);
        }
        var operation = (jQuery('#invoice-filter-operation').val() || window.invoiceOperationFilter || 'all');
        if (operation && operation !== 'all') {
            params.set('operation_filter', operation);
        }
        var searchInput = jQuery('#invoice-table_filter input[type="search"]');
        var search = searchInput.length ? (searchInput.val() || '') : (window.invoiceListSearch || '');
        if (search) {
            params.set('search', search);
        }
        var qs = params.toString();
        jQuery('#invoice-table a[href*="/invoices/"]').each(function () {
            var href = this.getAttribute('href') || '';
            var base = href.split('?')[0].split('#')[0];
            if (!/\/invoices\/\d+$/.test(base)) {
                return;
            }
            this.setAttribute('href', base + (qs ? '?' + qs : ''));
        });
    };
</script>
{!! $dataTable->scripts() !!}
@endsection

@isset($reviewInbox)
    @push('scripts')
        @include('review.editor')
    @endpush
@endisset

<style>
    .fade-out {
        opacity: 0;
        transition: opacity 0.5s ease-out;
    }

    .filter-invoice-summary {
        cursor: pointer;
    }

    .filter-invoice-summary.active-filter {
        box-shadow: 0 0 0 2px var(--bs-primary);
    }

    #invoice-operation-filter-wrapper .form-group {
        margin-bottom: 0;
        min-width: 8rem;
    }

    #invoice-operation-filter-wrapper .select2-container {
        width: 100% !important;
        min-width: 8rem;
    }
</style>

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Invoices') }}</h4>
        <p class="text-muted">{{ __('Manage your receipts') }}</p>
    </div>
    <div class="d-flex align-items-center flex-wrap gap-2 mt-3 mt-md-0">
        @can('viewAny', App\Models\Invoice::class)
            @if (! empty($invoiceSyncProviders ?? []))
                <form action="{{ route('invoice.sync-inbound') }}" method="POST" class="m-0">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary waves-effect waves-light"
                        title="{{ collect($invoiceSyncProviders)->map(fn ($p) => __('invoice_sync.providers.'.$p))->implode(', ') }}">
                        <i class="ti ti-refresh me-1"></i>{{ __('invoice_sync.sync_button') }}
                    </button>
                </form>
            @endif
        @endcan
        @can('create', App\Models\Payment::class)
            <a href="{{ route('expense.create') }}" class="btn btn-outline-primary waves-effect waves-light">
                <i class="ti ti-receipt me-1"></i>Añadir gasto
            </a>
        @endcan
        @can('create', App\Models\Invoice::class)
            <a href="{{ route('invoice.create') }}" class="btn btn-primary waves-effect waves-light">
                <i class="ti ti-plus me-1"></i>Crear factura
            </a>
        @endcan
    </div>
</div>

@include('partials.invoice-summary-cards', [
    'invoiceStats' => $invoiceStats,
    'visibleFilters' => $invoiceSummaryFilters ?? ['unpaid', 'credit_notes', 'collected', 'overdue', 'draft'],
])

@if(session('success'))
<div id="toast-container" class="toast-top-right">
    <div class="toast toast-success" aria-live="polite" style="display: block;">
        <div class="toast-message">{{ session('success') }}</div>
    </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
    var toastElement = document.getElementById('toast-container');
    var toast = new bootstrap.Toast(toastElement, {
        animation: true,
        delay: 1000,
        autohide: true
    });
    toast.show();
  });
</script>
@endif

@if (session('warning'))
    <div class="alert alert-warning alert-dismissible" role="alert">
        {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

@if (session('error'))
    <div class="alert alert-danger alert-dismissible" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

@unless ($actingAsClient ?? false)
<div id="invoice-operation-filter-wrapper" class="d-inline-flex align-items-center flex-shrink-0 text-start d-none">
    <label for="invoice-filter-operation" class="form-label mb-0 me-2 text-nowrap">{{ __('Operation') }}</label>
    <x-input-select
        id="invoice-filter-operation"
        :aria-label="__('Operation')"
        :options="['all' => __('All'), 'sell' => __('Sale'), 'buy' => __('Purchase')]"
        :value="$initialOperationFilter ?? 'all'"
        :allow-clear="false"
        :search="false"
    />
</div>
@endunless

<div class="card">
    <div class="card-body">
        {{ $dataTable->table(['class' => 'table table-hover dt-responsive nowrap w-100']) }}
    </div>
</div>

<script>
    function deleteRecord(id, element) {
        Swal.fire({
            title: 'Are you sure you want to delete this record?',
            text: 'This action cannot be undone',
            icon: 'warning',
            showCloseButton: false,
            showCancelButton: false,
            confirmButtonColor: '#3085d6',
            confirmButtonText: 'Yes, delete'
        }).then((result) => {
            if (result.isConfirmed) {
                fetch("{{ route('invoice.destroy', ['id' => ':ID']) }}".replace(':ID', id), {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    }
                }).then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok.');
                    }
                    return response.json();
                }).then(data => {
                    console.log('Response data:', data);

                    const toastHTML = `
                        <div id="toast-container" class="toast-top-right">
                            <div class="toast toast-success" aria-live="polite" style="display: block;">
                                <div class="toast-message">${data.success}</div>
                            </div>
                        </div>
                    `;
                    document.body.insertAdjacentHTML('beforeend', toastHTML);
                    var toastElement = document.getElementById('toast-container');
                    var toast = new bootstrap.Toast(toastElement, {
                        animation: true,
                        delay: 3000,
                        autohide: true
                    });
                    toast.show();

                    const row = element.closest('tr');
                    if (row) {
                        row.classList.add('fade-out');
                        row.addEventListener('transitionend', () => {
                            row.remove();
                        });
                    } else {
                        console.error('No se encontró la fila correspondiente.');
                    }
                }).catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Ha ocurrido un error al eliminar el registro', 'error');
                });
            }
        });
    }
</script>
@endsection

