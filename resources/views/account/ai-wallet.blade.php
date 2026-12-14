@extends('layouts/layoutMaster')

@section('title', 'Créditos IA')

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div>
        <h4 class="mb-1 mt-3"><span class="text-muted fw-light">Cuentas/</span> {{ $team->name }}</h4>
        <p class="text-muted">Créditos IA · 100 créditos = 1 USD</p>
    </div>
    <a href="{{ route('account-management') }}" class="btn btn-label-secondary">
        <i class="ti ti-arrow-left me-1"></i>Volver
    </a>
</div>
@if(session('success'))
    <div class="alert alert-success" role="status">{{ session('success') }}</div>
@endif
@error('reference')
    <div class="alert alert-danger" role="alert">{{ $message }}</div>
@enderror
<div class="card mb-4">
    <dl class="card-body row mb-0">
        @foreach(['paid' => 'Créditos pagados', 'bonus' => 'Créditos demo', 'balance' => 'Saldo total', 'monthly_free' => 'Mínimo mensual'] as $key => $label)
            <div class="col-md-3">
                <dt class="text-muted">{{ $label }}</dt>
                <dd class="fs-4">{{ number_format($summary[$key], $key === 'monthly_free' ? 0 : 2, ',', '.') }}</dd>
            </div>
        @endforeach
    </dl>
</div>
<div class="card">
    <form class="card-body" method="POST" action="{{ route('account.ai-wallet.update', $team) }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="reference" value="{{ $reference }}">
        <fieldset class="mb-3">
            <legend class="form-label">Modalidad de pago</legend>
            @foreach(['prepaid' => 'Prepago', 'postpaid' => 'Pospago'] as $mode => $label)
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="mode" id="{{ $mode }}" value="{{ $mode }}"
                        @checked(old('mode', $summary['mode']) === $mode) required>
                    <label class="form-check-label" for="{{ $mode }}">{{ $label }}</label>
                </div>
            @endforeach
            @error('mode')
                <div class="text-danger">{{ $message }}</div>
            @enderror
        </fieldset>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label" for="monthly_free">Mínimo gratuito mensual</label>
                <input class="form-control @error('monthly_free') is-invalid @enderror" id="monthly_free" name="monthly_free" type="number"
                    min="0" max="2147483647" step="1" required autocomplete="off"
                    value="{{ old('monthly_free', $summary['monthly_free_override']) }}" aria-describedby="monthly-free-help">
                @error('monthly_free')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
                <div class="form-text" id="monthly-free-help">Cada mes se completa el saldo demo hasta este mínimo. El global es {{ number_format(config('services.stripe.growhit_credits.monthly_free'), 0, ',', '.') }} créditos; 0 o un valor menor usa ese piso. 100 créditos = 1 USD.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="bonus">Añadir créditos demo (opcional)</label>
                <input class="form-control @error('bonus') is-invalid @enderror" id="bonus" name="bonus" type="number"
                    min="1" max="2147483647" step="1" autocomplete="off" aria-describedby="bonus-help">
                @error('bonus')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
                <div class="form-text" id="bonus-help">Se suman al saldo actual. Dejá el campo vacío para cambiar solo la modalidad o el mínimo mensual.</div>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Guardar</button>
    </form>
</div>
@endsection
