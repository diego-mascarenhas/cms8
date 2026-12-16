@extends('meeting-report.layout')

@section('actions')
<div class="d-flex flex-wrap gap-2 d-print-none">
    @if ($print)
        <a href="{{ route('meeting-report.public', $token) }}" class="btn btn-outline-dark">Volver al informe</a>
        <button type="button" id="print" class="btn btn-dark">Imprimir / Guardar PDF</button>
    @else
        <a href="{{ route('meeting-report.print', $token) }}" class="btn btn-outline-dark">
            <i class="ti ti-printer me-1" aria-hidden="true"></i> Imprimir / Guardar PDF
        </a>
    @endif
</div>
@endsection

@section('content')
@if ($print)
    <p class="alert alert-info d-print-none">
        Elige «Guardar como PDF» al imprimir. Desactiva los encabezados y pies de página del navegador para que el enlace privado no aparezca en el documento.
    </p>
@endif
<header class="mb-4">
    <div class="d-flex flex-wrap align-items-center gap-2 small mb-2">
        <strong class="text-uppercase">Informe de reunión</strong>
        <span class="badge bg-label-dark">{{ $report->kind === 'simulation' ? 'Simulación' : 'En vivo' }}</span>
        <time datetime="{{ $journal['started'] }}">{{ \Illuminate\Support\Carbon::parse($journal['started'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY · HH:mm [UTC]Z') }}</time>
    </div>
    <h1 class="fw-bold">{{ $report->title }}</h1>
    <p class="mb-0">
        {{ $clock($journal['duration']) }} de duración · {{ count($stats['speakers']) }} participantes ·
        @unless ($chatOnly)
            {{ count($journal['turns']) }} intervenciones ·
        @endunless
        {{ count($journal['chat'] ?? []) }} mensajes de LiveKit
    </p>
    @unless ($print)
        <nav class="d-flex flex-wrap gap-3 mt-3 d-print-none" aria-label="Índice del informe">
            <a href="#reproductor" class="text-dark text-decoration-underline">Línea de tiempo</a>
            <a href="#participacion" class="text-dark text-decoration-underline">Participación</a>
            @unless ($chatOnly)
                <a href="#analisis" class="text-dark text-decoration-underline">Evolución del análisis</a>
            @endunless
            <a href="#registro" class="text-dark text-decoration-underline">{{ $chatOnly ? 'Chat original' : 'Transcripción y chat' }}</a>
            <a href="#continuacion" class="text-dark text-decoration-underline">Aportes posteriores</a>
        </nav>
    @endunless
</header>

@foreach ($journal['warnings'] as $warning)
    <p class="alert alert-warning">{{ $warning }}</p>
@endforeach

@if ($chatOnly)
    <p class="alert alert-info">Acta del chat público desde que se inició el registro. No se grabaron el audio, la cámara ni la pantalla.</p>
@endif
@if (!$chatOnly || $summary)
<section id="resumen" @class(['border-start border-4 border-info ps-3 mb-4', 'bg-white rounded-end p-4' => !$print])>
    <h2 class="h4">Resumen ejecutivo</h2>
    @if ($summary)
        <p class="small text-muted">
            {{ $summary['final'] ? 'Cierre' : 'Análisis parcial' }} · {{ $clock($summary['received']) }}
        </p>
        @include('meeting-report.analysis', ['snapshot' => $summary])
    @else
        <p>Sin análisis de contenido.</p>
    @endif
</section>
@endif

@unless ($print)
    @include('meeting-report.player')
@endunless

<section id="participacion" class="mb-4">
    <h2 class="h4">Participación</h2>
    @unless ($chatOnly)
        <p>Estimación por actividad de voz. Cada porcentaje representa una parte del tiempo hablado, incluidas las voces simultáneas.</p>
    @endunless
    @foreach ($stats['speakers'] as $speaker)
        <div class="border-top py-2">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <strong>{{ $speaker['name'] }}</strong>
                <span>{{ $speaker['role'] }}</span>
                <span class="ms-md-auto">Mensajes: {{ $speaker['messages'] ?? 0 }}</span>
                @unless ($chatOnly)
                    <span>· {{ $speaker['count'] }} intervenciones · {{ number_format($speaker['seconds'], 1, ',', '.') }} s</span>
                    <strong>{{ number_format($speaker['share'], 1, ',', '.') }} %</strong>
                @endunless
            </div>
            @unless ($chatOnly)
                <progress class="w-100 d-print-none" value="{{ $speaker['share'] }}" max="100" aria-label="Participación de {{ $speaker['name'] }}"></progress>
            @endunless
        </div>
    @endforeach
    @unless ($chatOnly)
    <p class="border-top pt-3">
        Sin voz detectada: <strong>{{ number_format($stats['silence'], 1, ',', '.') }} s</strong> ·
        Tramos con voces superpuestas: <strong>{{ count($stats['overlaps']) }}</strong>
    </p>
    @foreach ($stats['overlaps'] as $overlap)
        <div class="mb-1">
            @include('meeting-report.time', ['at' => $overlap['start']])
            – {{ $clock($overlap['end']) }} · {{ implode(' y ', $overlap['speakers']) }}
        </div>
    @endforeach
    @endunless
</section>

@unless ($chatOnly)
<section id="analisis" class="mb-4">
    <h2 class="h4">Evolución del análisis</h2>
    @forelse ($snapshots as $snapshot)
        <div class="border-top py-3">
            <div class="mb-2">
                @if ($snapshot['received'] <= $journal['duration'] && !$snapshot['final'])
                    @include('meeting-report.time', ['at' => $snapshot['received']])
                @else
                    <span class="font-monospace">{{ $clock($snapshot['received']) }}</span>
                @endif
                {{ $snapshot['final'] ? 'Cierre' : 'Análisis parcial' }}
            </div>
            @if ($snapshot === $summary)
                <p class="mb-0">{{ $snapshot['topic'] }} · <a class="text-dark text-decoration-underline" href="#resumen">Ver resumen ejecutivo al inicio del informe</a></p>
            @else
                @include('meeting-report.analysis')
            @endif
        </div>
    @empty
        <p>Sin actualizaciones de análisis.</p>
    @endforelse
</section>
@endunless

<section id="registro">
    <h2 class="h4">{{ $chatOnly ? 'Chat original' : 'Transcripción y chat original' }}</h2>
    @unless ($chatOnly)
        <p>Intervenciones de voz y mensajes de LiveKit por orden de aparición.</p>
    @endunless
    @forelse ($events as $event)
        @php($isChat = isset($event['at']))
        <article @class(['py-3 px-2 border-top', 'bg-white' => $isChat])
            @if ($isChat)
                data-chat="{{ $event['at'] }}"
            @else
                data-start="{{ $event['start'] }}" data-end="{{ $event['end'] }}"
                data-received="{{ $event['received'] ?? $event['start'] }}"
            @endif>
            @include('meeting-report.time', ['at' => $isChat ? $event['at'] : $event['start']])
            @if ($isChat)
                <span class="badge bg-label-info">Chat de LiveKit</span>
            @else
                <small class="font-monospace">– {{ $clock($event['end']) }}</small>
            @endif
            <strong class="ms-1">{{ $isChat ? $event['author'] : $event['speaker'] }}</strong>
            <p class="mb-0 mt-1">{!! nl2br(e(($event['text'] ?? '') !== '' ? $event['text'] : '[Sin transcribir]')) !!}</p>
        </article>
    @empty
        <p>No hay intervenciones ni mensajes registrados.</p>
    @endforelse
</section>
@include('meeting-report.discussion')
@endsection

@section('scripts')
<script nonce="{{ request()->attributes->get('reportNonce') }}">
    @if ($print)
        document.getElementById('print').addEventListener('click', () => window.print());
    @else
        @include('meeting-report.timeline')
    @endif
</script>
@endsection
