@extends('layouts/layoutMaster')

@section('title', 'Detalle de incidencia')

@section('page-script')
<script>
    document.getElementById('copy-markdown').addEventListener('click', async function () {
        const source = document.getElementById('report-markdown');
        const feedback = document.getElementById('copy-feedback');
        try {
            await navigator.clipboard.writeText(source.value);
            feedback.className = 'text-success small';
            feedback.textContent = 'Informe copiado al portapapeles.';
        } catch {
            source.focus();
            source.select();
            feedback.className = 'text-warning small';
            feedback.textContent = 'No se pudo copiar automáticamente. Copia el texto seleccionado.';
        }
    });
</script>
@endsection

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3"><a class="text-muted fw-light" href="{{ route('dev.issues.index') }}">Incidencias /</a> Detalle</h4>
        <p class="text-muted">Consulta el diagnóstico y los datos del último evento.</p>
    </div>
    <a class="btn btn-label-secondary" href="{{ route('dev.issues.index') }}"><i class="ti ti-arrow-left me-1"></i>Volver</a>
</div>
<div class="card mb-4">
    <div class="card-body text-break">
        {!! \Illuminate\Support\Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
    </div>
</div>
<div class="card">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h5 class="mb-0"><label for="report-markdown">Informe Markdown (.md)</label></h5>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span id="copy-feedback" role="status"></span>
            <button type="button" id="copy-markdown" class="btn btn-label-primary">
                <i class="ti ti-copy me-1"></i>Copiar Markdown
            </button>
        </div>
    </div>
    <div class="card-body">
        <textarea id="report-markdown" class="form-control font-monospace" rows="12" readonly>{{ $markdown }}</textarea>
    </div>
</div>
@endsection
