@extends('layouts/layoutMaster')

@section('title', 'Revisiones')

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/flatpickr/flatpickr.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/flatpickr/flatpickr.js') }}"></script>
    <script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
@endsection

@section('content')
@php
    $types = collect(\App\Enums\ReviewTarget::cases())->filter(fn ($type) => $type->availableTo(auth()->user()))
        ->mapWithKeys(fn ($type) => [$type->value => $type->label()]);
    $assignees = $items->pluck('responsible.name', 'responsible_id')->sort();
    $priorities = \App\Models\ReviewItem::PRIORITIES;
    $statuses = \App\Models\ReviewItem::STATUSES;
    $activeView = $alerts ? 'alerts' : ($history ? 'history' : 'open');
    $tabs = [
        'open' => ['label' => 'Abiertas', 'icon' => 'pin', 'empty' => 'No hay revisiones abiertas'],
        'alerts' => ['label' => 'Avisos', 'icon' => 'bell', 'empty' => 'No tenés avisos pendientes'],
        'history' => ['label' => 'Resueltas', 'icon' => 'history', 'empty' => 'Todavía no hay revisiones resueltas'],
    ];
@endphp
<div class="mb-3">
    <h4 class="mb-1 mt-3">Revisiones</h4>
    <p class="text-muted mb-0">Guardá registros para revisarlos después o asignarlos a tu equipo.</p>
</div>
<div class="card">
    <nav aria-label="Vistas de revisiones">
        <ul class="nav nav-tabs flex-nowrap mx-0 overflow-auto px-2 px-sm-3">
            @foreach ($tabs as $key => $tab)
                <li class="nav-item flex-shrink-0">
                    <a class="nav-link px-2 px-sm-3 py-3 {{ $key === $activeView ? 'active' : '' }}"
                       href="{{ route('reviews.index', $key === 'open' ? [] : ['view' => $key]) }}" @if ($key === $activeView) aria-current="page" @endif>
                        <i class="ti ti-{{ $tab['icon'] }} ti-sm me-2 d-none d-sm-inline-block" aria-hidden="true"></i>
                        {{ $tab['label'] }}
                        @if ($key === 'alerts' && !empty($reviewInbox['alerts']))
                            <span class="badge bg-danger rounded-pill ms-2">{{ $reviewInbox['alerts'] }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
    @if ($items->isEmpty())
        <div class="card-body d-flex flex-column align-items-center text-center py-5">
            <div class="bg-label-primary rounded-circle d-inline-flex p-3 mb-3" aria-hidden="true">
                <i class="ti ti-{{ $tabs[$activeView]['icon'] }} ti-lg"></i>
            </div>
            <h5 class="mb-2">{{ $tabs[$activeView]['empty'] }}</h5>
            @if ($alerts)
                <p class="text-muted mb-0">Acá aparecen las asignaciones, los recordatorios y los avisos de resolución.</p>
            @elseif ($history)
                <p class="text-muted mb-0">Cuando resolvés una revisión, queda acá con sus comentarios.</p>
            @else
                <p class="text-muted mb-1">En la ficha de un cliente, usá el pin junto al registro que querés revisar.</p>
                <small class="text-muted">Con <strong>Mayús + clic</strong> lo guardás sin nota.</small>
            @endif
        </div>
    @else
        <div class="card-body">
            <div class="row g-2 mb-3" id="review-filters">
                @foreach(['assignee' => ['Responsable', $assignees], 'type' => ['Tipo', $types], 'priority' => ['Prioridad', $priorities], 'status' => ['Estado', $statuses]] as $key => [$label, $options])
                    <div class="col-6 col-lg">
                        <label class="form-label" for="filter-{{ $key }}">{{ $label }}</label>
                        <select class="form-select" id="filter-{{ $key }}" data-filter="{{ $key }}">
                            <option value="">Todos</option>
                            @foreach($options as $value => $option)
                                <option value="{{ $value }}">{{ $key === 'assignee' && $value == auth()->id() ? 'Yo' : $option }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="col-6 col-lg">
                    <label class="form-label" for="review-from">Creada desde</label>
                    <div class="input-group">
                        <input class="form-control" type="text" id="review-from" placeholder="dd/mm/aaaa" autocomplete="off">
                        <button type="button" class="btn btn-outline-secondary px-2" data-clear-date aria-label="Quitar filtro de fecha" title="Quitar filtro de fecha">
                            <i class="ti ti-x ti-sm" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>
            <table class="table table-hover w-100" id="review-table">
                <thead>
                    <tr>
                        <th>Registro y motivo</th>
                        <th>Responsable</th>
                        <th>Prioridad</th>
                        <th>Estado</th>
                        <th>{{ $history ? 'Resolución' : 'Recordatorio' }}</th>
                        <th class="all text-center">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($items as $item)
                        @php
                            $source = $item->reviewable;
                            $type = \App\Enums\ReviewTarget::forModel($source);
                            $date = $item->resolved_at ?? $item->remind_at;
                            $priorityTone = ['normal' => 'secondary', 'high' => 'warning', 'urgent' => 'danger'][$item->priority];
                            $statusTone = ['pending' => 'warning', 'in_progress' => 'info', 'resolved' => 'success'][$item->status];
                        @endphp
                        <tr data-type="{{ $type->value }}" data-assignee="{{ $item->responsible_id }}" data-priority="{{ $item->priority }}"
                            data-status="{{ $item->status }}" data-created="{{ $item->created_at->toDateString() }}">
                            <td>
                                <small class="text-muted d-block">
                                    <i class="ti ti-{{ $item->shared ? 'users' : 'lock' }} ti-xs" title="{{ $item->shared ? 'Equipo' : 'Personal' }}"></i>
                                    {{ $type->label() }} · {{ $item->created_at->format('d/m/Y') }}
                                    @if ($item->comments_count)<i class="ti ti-message ti-xs ms-1"></i> {{ $item->comments_count }}@endif
                                </small>
                                <a class="fw-medium text-break" href="{{ $type->url($source) }}">{{ $type->title($source) }}</a>
                                @if($item->note)<div class="small text-break">{{ Str::limit($item->note, 120) }}</div>@endif
                            </td>
                            <td>{{ $item->responsible?->name }}</td>
                            <td data-order="{{ array_search($item->priority, array_keys($priorities), true) }}"><span class="badge bg-label-{{ $priorityTone }}">{{ $priorities[$item->priority] }}</span></td>
                            <td><span class="badge bg-label-{{ $statusTone }}">{{ $statuses[$item->status] }}</span></td>
                            <td data-order="{{ $date?->timestamp ?? 0 }}">
                                @if($item->hasAlertFor(auth()->user()))<i class="ti ti-bell text-warning ti-sm" title="Aviso sin leer"></i>@endif
                                @if($date)<time datetime="{{ $date->toIso8601String() }}">{{ $date->format('d/m/Y H:i') }}</time>@endif
                            </td>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-label-primary" data-review-open="{{ route('reviews.show', $item->id) }}">
                                    {{ !$item->resolved_at && $item->editableBy(auth()->user()) ? 'Revisar' : 'Ver' }}
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection

@push('scripts')
    @include('review.editor')
    <script>
    $(function () {
        const table = document.getElementById('review-table');
        if (!table) return;
        const filters = $('#review-filters select');
        const from = document.getElementById('review-from');
        table.querySelectorAll('time').forEach(time => {
            time.textContent = new Date(time.dateTime).toLocaleString('es-ES', {dateStyle: 'short', timeStyle: 'short'});
        });
        $.fn.dataTable.ext.search.push(function (settings, data, index) {
            if (settings.nTable !== table) return true;
            const row = settings.aoData[index].nTr.dataset;
            return row.created >= from.value && filters.toArray().every(input => !input.value || row[input.dataset.filter] === input.value);
        });
        const board = $(table).DataTable({
            language: { url: @json(asset('js/datatables/es.json')) },
            pageLength: 25, dom: 'frtip', responsive: true, select: false,
            order: [[{{ $history ? 4 : 2 }}, 'desc']],
            columnDefs: [{targets: -1, orderable: false, searchable: false}]
        });
        filters.select2({width: '100%', minimumResultsForSearch: 8}).on('change', () => board.draw());
        from.addEventListener('change', () => board.draw());
    });
    </script>
@endpush
