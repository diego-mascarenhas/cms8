@extends('layouts/layoutMaster')

@section('title', __('Payments'))

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Payments') }}</h4>
        <p class="text-muted">{{ __('Manage your payments') }}</p>
    </div>
    <div class="mt-3 mt-md-0 d-flex flex-wrap gap-2">
        <a href="{{ route('payments.reconcile', ['rebuild' => 1]) }}" class="btn btn-primary">
            <i class="ti ti-transfer-in me-1"></i>{{ __('payment_sync.mercadopago.open_queue') }}
        </a>
    </div>
</div>

@if (session('success'))
    <div class="alert alert-success alert-dismissible" role="alert">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if (session('error'))
    <div class="alert alert-danger alert-dismissible" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<div id="payment-table-filters" class="d-flex flex-wrap align-items-center gap-2 text-start d-none">
    <label for="payment-account-filter" class="form-label mb-0 text-nowrap">{{ __('Account') }}</label>
    <div class="w-px-200 text-start">
        <x-input-select
            id="payment-account-filter"
            :options="$accountFilterOptions"
            value="all"
            :allow-clear="false"
        />
    </div>
    <label for="payment-status-filter" class="form-label mb-0 text-nowrap">{{ __('Status') }}</label>
    <div class="w-px-200 text-start">
        <x-input-select
            id="payment-status-filter"
            :options="$statusFilterOptions"
            value="all"
            :allow-clear="false"
            :search="false"
        />
    </div>
</div>

<div class="card mb-4">
    <div class="card-widget-separator-wrapper">
        <div class="card-body card-widget-separator">
            <div class="row gy-4 gy-sm-1">
                <div class="col-sm-6 col-lg-4">
                    <div class="d-flex justify-content-between align-items-start card-widget-1 border-end pb-3 pb-sm-0">
                        <div>
                            <h6 class="mb-2">{{ __('Pending') }}</h6>
                            <h4 class="mb-0">{{ number_format($paymentSummary['actionable_count']) }}</h4>
                        </div>
                        <span class="avatar me-sm-4">
                            <a
                                href="#"
                                class="avatar-initial bg-label-warning rounded payment-summary-filter"
                                data-status-filter="actionable"
                                title="{{ __('Filter by :status', ['status' => __('Pending')]) }}"
                            >
                                <i class="ti ti-clock ti-md"></i>
                            </a>
                        </span>
                    </div>
                    <hr class="d-none d-sm-block d-lg-none me-4">
                </div>
                <div class="col-sm-6 col-lg-4">
                    <div class="d-flex justify-content-between align-items-start card-widget-2 border-end pb-3 pb-sm-0">
                        <div>
                            <h6 class="mb-2">{{ __('Approved') }}</h6>
                            <h4 class="mb-0">{{ number_format($paymentSummary['approved_count']) }}</h4>
                        </div>
                        <span class="avatar me-sm-4">
                            <a
                                href="#"
                                class="avatar-initial bg-label-success rounded payment-summary-filter"
                                data-status-filter="2"
                                title="{{ __('Filter by :status', ['status' => __('Approved')]) }}"
                            >
                                <i class="ti ti-circle-check ti-md"></i>
                            </a>
                        </span>
                    </div>
                    <hr class="d-none d-sm-block d-lg-none">
                </div>
                <div class="col-sm-6 col-lg-4">
                    <div class="d-flex justify-content-between align-items-start card-widget-3 pb-3 pb-sm-0">
                        <div>
                            <h6 class="mb-2">{{ __('Failed') }}</h6>
                            <h4 class="mb-0">{{ number_format($paymentSummary['failed_count']) }}</h4>
                        </div>
                        <span class="avatar me-sm-4">
                            <a
                                href="#"
                                class="avatar-initial bg-label-danger rounded payment-summary-filter"
                                data-status-filter="failed"
                                title="{{ __('Filter by :status', ['status' => __('Failed')]) }}"
                            >
                                <i class="ti ti-alert-triangle ti-md"></i>
                            </a>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="payment-mp-matches" class="card mb-4" hidden>
    <div class="card-body">
        <h6 class="mb-1">{{ __('payment_sync.mercadopago.search_matches_title') }}</h6>
        <p class="text-muted small mb-3">{{ __('payment_sync.mercadopago.search_matches_hint') }}</p>
        <div id="payment-mp-matches-list" class="d-flex flex-column gap-2"></div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        {!! $dataTable->table(['class' => 'table table-hover']) !!}
    </div>
</div>
@endsection

@section('vendor-style')
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css')}}" />
@endsection

@section('vendor-script')
<script src="{{asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js')}}"></script>
@endsection

@section('page-style')
<style>
    .payment-summary-filter {
        cursor: pointer;
        transition: transform 0.2s ease-in-out, box-shadow 0.2s ease-in-out;
    }

    .payment-summary-filter:hover {
        transform: scale(1.05);
    }

    .payment-summary-filter.active-filter {
        transform: scale(1.1);
        box-shadow: 0 0 0 3px rgba(var(--bs-primary-rgb), 0.25);
    }
</style>
@endsection

@section('page-script')
{!! $dataTable->scripts() !!}
<script>
    $(function () {
        var $filter = $('#payment-status-filter');

        function syncPaymentSummaryIcons() {
            var filter = String($filter.val() || 'all');
            $('.payment-summary-filter').removeClass('active-filter');
            if (filter !== 'all') {
                $('.payment-summary-filter[data-status-filter="' + filter + '"]').addClass('active-filter');
            }
        }

        function applyPaymentSummaryFilter(filter) {
            if (String($filter.val()) === String(filter)) {
                $filter.val('all').trigger('change');
            } else {
                $filter.val(filter).trigger('change');
            }
        }

        $filter.on('change', syncPaymentSummaryIcons);

        $('.payment-summary-filter').on('click', function (e) {
            e.preventDefault();
            applyPaymentSummaryFilter($(this).data('status-filter'));
        });

        $('#payment-table').on('xhr.dt', function (event, settings, json) {
            var box = document.getElementById('payment-mp-matches');
            var list = document.getElementById('payment-mp-matches-list');
            var matches = (json && json.mercadopago_matches) || [];

            if (! box || ! list) {
                return;
            }

            list.replaceChildren();

            if (! matches.length) {
                box.hidden = true;
                return;
            }

            matches.forEach(function (match) {
                var row = document.createElement('div');
                row.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2';

                var label = document.createElement('span');
                label.textContent = match.text || '';
                row.appendChild(label);

                if (match.assign_url) {
                    var link = document.createElement('a');
                    link.className = 'btn btn-sm btn-primary';
                    link.href = match.assign_url;
                    link.textContent = @json(__('payment_sync.mercadopago.assign_action'));
                    row.appendChild(link);
                }

                list.appendChild(row);
            });

            box.hidden = false;
        });
    });
</script>
@endsection
