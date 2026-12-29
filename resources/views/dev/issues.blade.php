@extends('layouts/layoutMaster')

@section('title', 'Incidencias')

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
@endsection

@section('page-script')
    <script>
        $(function () {
            $('#sentry-issues').DataTable({
                order: [[4, 'desc']],
                columnDefs: [{ targets: 5, orderable: false, searchable: false }],
                language: {
                    url: '//cdn.datatables.net/plug-ins/1.13.4/i18n/{{ app()->getLocale() === 'es' ? 'es-ES' : (app()->getLocale() === 'pt' ? 'pt-PT' : 'en') }}.json'
                },
                lengthChange: false,
                autoWidth: false
            });
        });
    </script>
@endsection

@section('content')
<div class="d-flex flex-column mb-3">
    <h4 class="mb-1 mt-3">Incidencias</h4>
</div>
@if ($error || session('downloadError'))
    <div class="alert alert-warning" role="alert">{{ $error ?? session('downloadError') }}</div>
@endif
@if (!$error)
    <div class="card">
        @if ($issues)
        <div class="table-responsive">
            <table id="sentry-issues" class="table table-hover align-middle">
            <thead>
                <tr>
                    <th>Proyecto</th>
                    <th>Incidencia</th>
                    <th>Prioridad</th>
                    <th>Eventos</th>
                    <th>Última vez (UTC)</th>
                    <th class="text-center">Informe</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($issues as $issue)
            <tr>
                <td>{{ $issue['project']['slug'] ?? $issue['project']['id'] ?? '—' }}</td>
                <td>
                    <div class="text-primary small">{{ $issue['shortId'] }}</div>
                    <div class="fw-medium text-break">{{ $issue['title'] }}</div>
                    <small class="text-muted text-break">{{ $issue['culprit'] ?? '' }}</small>
                </td>
                <td>
                    @switch($issue['priority'] ?? null)
                        @case('high') <span class="badge bg-label-danger">Alta</span> @break
                        @case('medium') <span class="badge bg-label-warning">Media</span> @break
                        @case('low') <span class="badge bg-label-secondary">Baja</span> @break
                        @default —
                    @endswitch
                </td>
                <td>{{ $issue['count'] }}</td>
                <td class="text-nowrap" data-order="{{ $issue['lastSeen'] }}">{{ \Illuminate\Support\Carbon::parse($issue['lastSeen'])->utc()->format('d/m/Y H:i') }}</td>
                <td class="text-center">
                    <a class="btn btn-sm btn-label-primary text-nowrap" href="{{ route('dev.issues.download', $issue['id']) }}" aria-label="Descargar informe de {{ $issue['shortId'] }}">
                        <i class="ti ti-download ti-sm me-1"></i> Descargar .md
                    </a>
                </td>
            </tr>
            @endforeach
            </tbody>
            </table>
        </div>
        @else
            <div class="card-body text-center text-muted">No hay incidencias abiertas en este período.</div>
        @endif
        @if ($cursors)
            <div class="card-footer d-flex gap-2 align-items-center">
                <small class="text-muted">La búsqueda se aplica al bloque actual.</small>
                @foreach ($cursors as $direction => $cursor)
                    <a class="btn btn-sm btn-label-secondary" href="{{ route('dev.issues.index', ['cursor' => $cursor]) }}">
                        {{ $direction === 'next' ? 'Siguiente bloque' : 'Bloque anterior' }}
                    </a>
                @endforeach
            </div>
        @endif
    </div>
@endif
@endsection
