@extends('layouts/layoutMaster')

@section('title', __('Reportar gap'))

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3"><span class="text-muted fw-light">{{ __('Assistant capability backlog') }}/</span> {{ __('Reportar gap') }}</h4>
        <p class="text-muted">{{ __('Registrá una consulta que el assistant no pudo resolver.') }}</p>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">{{ __('Nuevo pedido') }}</h5>
    <form class="card-body" action="{{ route('assistant-capability-request.store') }}" method="POST">
        @csrf
        <div class="row g-3">
            <div class="col-12">
                <label class="form-label" for="user_message">{{ __('Consulta del usuario') }} (*)</label>
                <textarea id="user_message" name="user_message" class="form-control @error('user_message') is-invalid @enderror" rows="4" required>{{ old('user_message') }}</textarea>
                @error('user_message')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <label class="form-label" for="assistant_reply_excerpt">{{ __('Respuesta del assistant') }}</label>
                <textarea id="assistant_reply_excerpt" name="assistant_reply_excerpt" class="form-control" rows="3">{{ old('assistant_reply_excerpt') }}</textarea>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="category">{{ __('Categoría') }}</label>
                <select id="category" name="category" class="form-select">
                    <option value="">{{ __('Auto') }}</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->value }}" @selected(old('category') === $category->value)>{{ $category->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-8">
                <label class="form-label" for="notes">{{ __('Notas') }}</label>
                <input id="notes" name="notes" type="text" class="form-control" value="{{ old('notes') }}">
            </div>
        </div>
        <div class="pt-4 d-flex">
            <button type="submit" class="btn btn-primary me-2">{{ __('Guardar') }}</button>
            <a href="{{ route('assistant-capability-request.index') }}" class="btn btn-label-secondary">{{ __('Cancelar') }}</a>
        </div>
    </form>
</div>
@endsection
