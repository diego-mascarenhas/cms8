@extends('layouts/layoutMaster')

@section('title', __('Asistente'))

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Asistente') }}</h4>
        <p class="text-muted mb-0">Una entrada pública para todos los sitios. El prompt de entrada de cada equipo es el mini embudo.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3 mt-md-0">
        <a href="{{ route('prompt-list') }}" class="btn btn-primary"><i class="ti ti-cpu me-1"></i>Prompts</a>
        <a href="{{ route('funnel-list') }}" class="btn btn-label-secondary"><i class="ti ti-filter me-1"></i>Embudos</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-6">
        <div class="card h-100 border-primary">
            <div class="card-body">
                <p class="text-primary fw-medium mb-1">Puerta pública</p>
                <h5 class="mb-2">POST /api/embed/automation/{token}/assistant</h5>
                <p class="mb-0 text-muted">El token es el sitio. El mensaje entra al prompt de entrada de ese equipo y sigue su embudo.</p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-body">
                <p class="text-muted fw-medium mb-1">Puerta del equipo</p>
                <h5 class="mb-2">POST /api/assistant/chat</h5>
                <p class="mb-0 text-muted">Quien administra entra logueado en /agent. Un solo agente, con las funciones del equipo.</p>
            </div>
        </div>
    </div>
</div>

<h5 class="mb-3">Sitios</h5>
<div class="row g-3 mb-4">
    @foreach ([
        ['Revision Alpha', 'Home del sitio', 'Misma API. El enlace de acceso identifica al cliente. La clave sale de CMS8_SITE_PROMPT_KEY.'],
        ['idoneo.dev', 'Widget de invitación', 'Entra por el token de su automatización y manda CMS8_SITE_PROMPT_KEY como prompt_key.'],
        ['Growhit', 'Demo pública', '/demo y /demo/{equipo} llaman a la misma API y mandan CMS8_SITE_PROMPT_KEY. /agent queda para quien administra.'],
        ['Pedimos Fácil', 'Botón de la tienda', 'Cada tienda entra por su token y manda CMS8_SITE_PROMPT_KEY. Vacío: usa el prompt de entrada del equipo.'],
    ] as [$site, $surface, $copy])
        <div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <h6 class="mb-1">{{ $site }}</h6>
                    <p class="text-muted small mb-2">{{ $surface }}</p>
                    <p class="mb-0">{{ $copy }}</p>
                </div>
            </div>
        </div>
    @endforeach
</div>

<h5 class="mb-1">Estimator</h5>
<p class="text-muted">Estos dos prompts no pasan por el chat público. La pantalla de presupuesto los llama en este orden.</p>
<div class="d-flex flex-column flex-lg-row align-items-stretch gap-3 mb-4">
    @foreach ($board['estimator'] as $index => $step)
        @if ($index > 0)
            <div class="d-flex align-items-center justify-content-center text-muted px-1">
                <i class="ti ti-arrow-right ti-lg d-none d-lg-inline"></i>
                <i class="ti ti-arrow-down ti-lg d-lg-none"></i>
            </div>
        @endif
        <div class="card flex-fill mb-0">
            <div class="card-body">
                <p class="text-muted small mb-1">{{ $index === 0 ? '1 · Recoge el pedido' : '2 · Arma el presupuesto' }}</p>
                <h6 class="mb-1">{{ $step['title'] }}</h6>
                <p class="mb-2"><code>projects:{{ $step['section_key'] }}</code></p>
                <p class="mb-3">{{ $step['detail'] }}</p>
                @if ($step['prompt'])
                    <a href="{{ route('prompt.show', $step['prompt']) }}">Abrir en Prompts</a>
                @else
                    <span class="badge bg-label-secondary">Todavía no está en este equipo</span>
                @endif
            </div>
        </div>
    @endforeach
</div>

<h5 class="mb-3">Prompts de {{ $team->name }}</h5>
<div class="row g-3 mb-4">
    @foreach ($board['lanes'] as $lane)
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="mb-1">{{ $lane['title'] }}</h6>
                    <p class="text-muted small mb-0">{{ $lane['detail'] }}</p>
                </div>
                <ul class="list-group list-group-flush">
                    @forelse ($lane['prompts'] as $prompt)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <a href="{{ route('prompt.show', $prompt) }}">{{ $prompt->section_label }}</a>
                            <code class="small">{{ $prompt->section_key }}</code>
                        </li>
                    @empty
                        <li class="list-group-item text-muted">Ninguno en este equipo.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    @endforeach
</div>
@endsection
