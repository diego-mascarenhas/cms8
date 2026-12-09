@extends('layouts/layoutMaster')

@section('title', __('Pedido de capacidad'))

@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}" />
@endsection

@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
@endsection

@section('page-script')
<script>
$(function () {
    $('#status, #category').select2({
        width: '100%',
        minimumResultsForSearch: Infinity,
        dropdownParent: $(document.body)
    });
});
</script>
@endsection

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3"><span class="text-muted fw-light">{{ __('Assistant capability backlog') }}/</span> #{{ $row->id }}</h4>
        <p class="text-muted">{{ __('Triage de gap del assistant') }}</p>
    </div>
    <div class="d-flex align-content-center flex-wrap gap-3">
        <a href="{{ route('assistant-capability-request.index') }}" class="btn btn-label-secondary">{{ __('Volver') }}</a>
    </div>
</div>

@if (session('success'))
<div class="alert alert-success alert-dismissible" role="alert">
    {{ session('success') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
</div>
@endif

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3">
            <div class="card-header"><h5 class="mb-0">{{ __('Consulta') }}</h5></div>
            <div class="card-body">
                <p class="mb-2"><strong>{{ __('Usuario') }}:</strong> {{ $row->user?->name ?? '—' }} ({{ $row->user?->email ?? '—' }})</p>
                <p class="mb-2"><strong>{{ __('Team') }}:</strong> {{ $row->team?->name ?? '—' }}</p>
                <p class="mb-2"><strong>{{ __('Origen') }}:</strong> {{ $row->source?->label() }} · <strong>{{ __('Veces') }}:</strong> {{ $row->occurrence_count }}</p>
                <p class="mb-0 whitespace-pre-wrap">{{ $row->user_message }}</p>
            </div>
        </div>
        @if ($row->assistant_reply_excerpt)
        <div class="card mb-3">
            <div class="card-header"><h5 class="mb-0">{{ __('Respuesta del assistant') }}</h5></div>
            <div class="card-body">
                <p class="mb-0 whitespace-pre-wrap">{{ $row->assistant_reply_excerpt }}</p>
            </div>
        </div>
        @endif
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><h5 class="mb-0">{{ __('Triage') }}</h5></div>
            <form class="card-body" method="POST" action="{{ route('assistant-capability-request.update', $row) }}">
                @csrf
                @method('PUT')
                <div class="mb-3">
                    <label class="form-label" for="status">{{ __('Estado') }}</label>
                    <select id="status" name="status" class="select2 form-select" required>
                        @foreach ($statuses as $status)
                            <option value="{{ $status->value }}" @selected(old('status', $row->status?->value) === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="category">{{ __('Categoría') }}</label>
                    <select id="category" name="category" class="select2 form-select">
                        <option value="">—</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->value }}" @selected(old('category', $row->category?->value) === $category->value)>{{ $category->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="external_url">{{ __('Issue / PR URL') }}</label>
                    <input id="external_url" name="external_url" type="url" class="form-control" value="{{ old('external_url', $row->external_url) }}">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="notes">{{ __('Notas') }}</label>
                    <textarea id="notes" name="notes" class="form-control" rows="4">{{ old('notes', $row->notes) }}</textarea>
                </div>
                <button type="submit" class="btn btn-primary">{{ __('Guardar') }}</button>
            </form>
        </div>
    </div>
</div>
@endsection
