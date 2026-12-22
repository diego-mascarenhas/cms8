@extends('layouts/layoutMaster')

@section('title', __('payment_sync.mercadopago.index_title'))

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('payment_sync.mercadopago.index_title') }}</h4>
        <p class="text-muted">{{ __('payment_sync.mercadopago.index_subtitle') }}</p>
    </div>
    <div class="mt-3 mt-md-0 d-flex flex-wrap gap-2">
        @can('create', App\Models\Payment::class)
            <a href="{{ route('payments.reconcile', ['rebuild' => 1]) }}" class="btn btn-primary">
                <i class="ti ti-transfer-in me-1"></i>{{ __('payment_sync.mercadopago.open_queue') }}
            </a>
        @endcan
        <a href="{{ route('payments.index') }}" class="btn btn-label-secondary">
            <i class="ti ti-arrow-left me-1"></i>{{ __('Back') }}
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
@if (session('warning'))
    <div class="alert alert-warning alert-dismissible" role="alert">
        {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<div id="mp-sync-assignment-filter-wrapper" class="d-flex align-items-center gap-2 text-start d-none">
    <label for="mp-sync-assignment-filter" class="form-label mb-0 text-nowrap">{{ __('payment_sync.mercadopago.filters.assignment') }}</label>
    <div class="w-px-250">
        <x-input-select
            id="mp-sync-assignment-filter"
            :options="[
                'unassigned' => __('payment_sync.mercadopago.filters.unassigned'),
                'stripe' => __('payment_sync.mercadopago.filters.stripe_linked'),
                'all' => __('payment_sync.mercadopago.filters.all'),
            ]"
            value="unassigned"
            :allow-clear="false"
        />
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

@section('page-script')
{!! $dataTable->scripts() !!}
@endsection
