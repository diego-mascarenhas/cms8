@extends('layouts/layoutMaster')

@section('title', 'Detalle de incidencia')

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3"><a class="text-muted fw-light" href="{{ route('dev.issues.index') }}">Incidencias /</a> Detalle</h4>
        <p class="text-muted">Consulta el diagnóstico y los datos del último evento.</p>
    </div>
    <a class="btn btn-label-secondary" href="{{ route('dev.issues.index') }}"><i class="ti ti-arrow-left me-1"></i>Volver</a>
</div>
<div class="card">
    <div class="card-body text-break">
        {!! \Illuminate\Support\Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
    </div>
</div>
@endsection
