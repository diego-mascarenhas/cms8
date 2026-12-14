@php
    $selectedPlan = old('plan', $selectedPlan ?? '');
    $selectedServerId = old('server_id', $selectedServerId ?? '');
    $isRequired = $required ?? false;
@endphp

<div class="col-md-6">
    <label for="plan" class="form-label">Plan @if($isRequired)(*)@endif</label>
    <select class="select2 form-select @error('plan') is-invalid @enderror"
        id="plan"
        name="plan"
        @if(! $selectedServerId) disabled @endif>
        @if($selectedServerId)
            <option value="">Cargando planes...</option>
        @else
            <option value="">Seleccionar servidor primero</option>
        @endif
    </select>
    <div id="plan-help" class="form-text d-none"></div>
    @error('plan')
        <div class="invalid-feedback d-block">{{ $message }}</div>
    @enderror
</div>
