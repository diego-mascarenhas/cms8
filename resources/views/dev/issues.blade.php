@extends('layouts/layoutMaster')

@section('title', 'Incidencias')

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}">
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
    <script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
@endsection

@section('page-script')
    <script>
        $(function () {
            $('#sentry-issues').DataTable({
                order: [[4, 'desc']],
                columnDefs: [{ targets: 5, orderable: false, searchable: false }],
                language: {
                    url: '/js/datatables/{{ strtolower(substr((string) session()->get('locale', app()->getLocale()), 0, 2)) }}.json'
                },
                dom: 'frtip',
                responsive: true,
                select: false,
                autoWidth: false
            });

            $('#sentry-issues').on('submit', '[data-resolve-issue]', async function (event) {
                event.preventDefault();
                const result = await Swal.fire({
                    title: '¿Marcar la incidencia como resuelta?',
                    text: `${this.dataset.resolveIssue} dejará de aparecer en la lista de incidencias abiertas.`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Sí, marcar como resuelta',
                    cancelButtonText: 'Cancelar',
                    buttonsStyling: false,
                    focusCancel: true,
                    customClass: {
                        confirmButton: 'btn btn-success me-2',
                        cancelButton: 'btn btn-label-secondary'
                    }
                });
                if (result.isConfirmed) {
                    this.querySelector('button').disabled = true;
                    this.submit();
                }
            });

            async function loadReport(url) {
                const response = await fetch(url, { redirect: 'error' });
                if (!response.ok || !response.headers.get('Content-Type')?.startsWith('text/markdown')) {
                    throw new Error('Report unavailable');
                }
                return response.text();
            }

            $('#sentry-issues').on('click', '[data-copy-report]', async function () {
                const feedback = $('#copy-feedback');
                this.disabled = true;
                feedback.removeClass('d-none alert-success alert-warning').addClass('alert-info').text('Copiando informe…');
                try {
                    const url = this.dataset.copyReport;
                    if (window.ClipboardItem && navigator.clipboard?.write) {
                        const content = loadReport(url).then(text => new Blob([text], { type: 'text/plain' }));
                        await navigator.clipboard.write([new ClipboardItem({ 'text/plain': content })]);
                    } else {
                        await navigator.clipboard.writeText(await loadReport(url));
                    }
                    feedback.removeClass('alert-info').addClass('alert-success').text('Informe copiado al portapapeles.');
                } catch {
                    feedback.removeClass('alert-info').addClass('alert-warning').text('No se pudo copiar el informe. Revisa el acceso al portapapeles e inténtalo de nuevo.');
                } finally {
                    this.disabled = false;
                }
            });
        });
    </script>
@endsection

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">Incidencias</h4>
        <p class="text-muted">Consulta los informes de las incidencias abiertas de tus proyectos.</p>
    </div>
</div>
<div id="copy-feedback" class="alert d-none" role="status"></div>
@if ($error || session('issueError'))
    <div class="alert alert-warning" role="alert">{{ $error ?? session('issueError') }}</div>
@elseif (session('issueSuccess'))
    <div class="alert alert-success" role="status">{{ session('issueSuccess') }}</div>
@endif
@if (!$error)
    <div class="card">
        @if ($issues)
        <div class="card-body">
            <table id="sentry-issues" class="table table-hover dt-responsive nowrap w-100">
            <thead>
                <tr>
                    <th>Proyecto</th>
                    <th>Incidencia</th>
                    <th class="text-center">Prioridad</th>
                    <th class="text-center">Eventos</th>
                    <th>Última vez (UTC)</th>
                    <th class="text-center all">Acciones</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($issues as $issue)
            <tr>
                <td>{{ $issue['project']['slug'] ?? $issue['project']['id'] ?? '—' }}</td>
                <td class="text-wrap">
                    <div class="text-primary small">{{ $issue['shortId'] }}</div>
                    <div class="fw-medium text-break">{{ $issue['title'] }}</div>
                    <small class="text-muted text-break">{{ $issue['culprit'] ?? '' }}</small>
                </td>
                <td class="text-center">
                    @switch($issue['priority'] ?? null)
                        @case('high') <span class="badge bg-label-danger">Alta</span> @break
                        @case('medium') <span class="badge bg-label-warning">Media</span> @break
                        @case('low') <span class="badge bg-label-secondary">Baja</span> @break
                        @default —
                    @endswitch
                </td>
                <td class="text-center">{{ $issue['count'] }}</td>
                <td class="text-nowrap" data-order="{{ $issue['lastSeen'] }}">{{ \Illuminate\Support\Carbon::parse($issue['lastSeen'])->utc()->format('d/m/Y H:i') }}</td>
                <td class="text-center">
                    @include('dev.action')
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
