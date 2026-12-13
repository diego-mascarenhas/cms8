@extends('layouts/layoutMaster')

@section('title', __('Service Details'))

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/flatpickr/flatpickr.css') }}">
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/flatpickr/flatpickr.js') }}"></script>
@endsection

@section('content')
@if (session('success'))
    <div class="alert alert-success mt-3">{{ session('success') }}</div>
@endif
@if (session('error'))
    <div class="alert alert-danger mt-3">{{ session('error') }}</div>
@endif
@php
    $frequencyLabel = $service->frequencyLabel();
    $currencyCode = $service->currency?->code ?? ($service->currency?->symbol ?? '');
    $proformaIsOverdue = app(\App\Services\Finance\RecurringPurchaseProformaIssuer::class)->isOverdue($service);
@endphp

<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">
            <span class="text-muted fw-light">{{ __('Service') }}/</span>
            {{ $service->description ?: __('Service').' #'.$service->id }}
        </h4>
        <p class="text-muted mb-0">{{ $service->client?->name }}</p>
    </div>
    <div class="d-flex align-content-center flex-wrap gap-2 mt-3 mt-md-0">
        <x-review-pin :target="$service" header />
        @can('update', $service)
            @if (! $service->subscription_id)
                <a href="{{ route('service.edit', $service->id) }}" class="btn btn-primary waves-effect waves-light">
                    <i class="ti ti-edit me-1"></i>{{ __('Edit') }}
                </a>
            @endif
            @if ($proformaIsOverdue)
                <form method="POST" action="{{ route('service.proforma', $service->id) }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-success waves-effect waves-light">
                        <i class="ti ti-file-invoice me-1"></i>Crear proforma
                    </button>
                </form>
            @endif
        @endcan
        @if (! empty($proforma))
            <a href="{{ route('expense.edit', $proforma) }}" class="btn btn-outline-primary waves-effect waves-light">
                <i class="ti ti-file-invoice me-1"></i>Editar proforma
            </a>
        @endif
        @if (! empty($cpanelHosting) && auth()->user()?->can('access-infrastructure-modules'))
            <a href="{{ route('domain.show', $cpanelHosting->id) }}" class="btn btn-outline-info waves-effect waves-light">
                <i class="ti ti-server me-1"></i>Hosting
            </a>
        @endif
        @if($service->client)
            <a href="{{ route('client.show', $service->client->id) }}" class="btn btn-outline-primary waves-effect waves-light">
                <i class="ti ti-building me-1"></i>Empresa
            </a>
        @endif
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">{{ __('Service Details') }}</h5>
    <div class="card-body">
        <div class="row mb-3">
            <div class="col-md-3 fw-medium">Cliente</div>
            <div class="col-md-9">
                @if($service->client)
                    <a href="{{ route('client.show', $service->client->id) }}" class="text-body">{{ $service->client->name }}</a>
                @endif
            </div>
        </div>
        <div class="row mb-3">
            <div class="col-md-3 fw-medium">Categoría</div>
            <div class="col-md-9">{{ $service->category?->name }}</div>
        </div>
        @if (filled($service->description))
            <div class="row mb-3">
                <div class="col-md-3 fw-medium">Descripción</div>
                <div class="col-md-9">{{ $service->description }}</div>
            </div>
        @endif
        <div class="row mb-3">
            <div class="col-md-3 fw-medium">Precio</div>
            <div class="col-md-9">
                @if($service->price !== null && (float) $service->price != 0.0)
                    {{ number_format((float) $service->price, 2) }} {{ $currencyCode }}
                @endif
            </div>
        </div>
        @if((float) ($service->discount ?? 0) > 0)
            <div class="row mb-3">
                <div class="col-md-3 fw-medium">Descuento</div>
                <div class="col-md-9">{{ $service->discount }}%</div>
            </div>
        @endif
        <div class="row mb-3">
            <div class="col-md-3 fw-medium">Frecuencia</div>
            <div class="col-md-9">{{ $frequencyLabel }}</div>
        </div>
        <div class="row mb-3">
            <div class="col-md-3 fw-medium">Próxima</div>
            <div class="col-md-9">{{ $service->next_billing ? $service->next_billing->format('d/m/Y') : '' }}</div>
        </div>
        <div class="row {{ empty($proforma) ? 'mb-0' : 'mb-3' }}">
            <div class="col-md-3 fw-medium">Estado</div>
            <div class="col-md-9">{!! $service->status_label !!}</div>
        </div>
        @if (! empty($proforma))
            <div class="row mb-0">
                <div class="col-md-3 fw-medium">Proforma</div>
                <div class="col-md-9">
                    <a href="{{ route('expense.edit', $proforma) }}">{{ $proforma->number }}</a>
                    @if ($proforma->items->first())
                        <span class="text-muted">· {{ $proforma->items->first()->description }}</span>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
