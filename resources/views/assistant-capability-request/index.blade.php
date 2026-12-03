@extends('layouts/layoutMaster')

@section('title', __('Assistant capability backlog'))

@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}" />
@endsection

@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
@endsection

@section('page-script')
{!! $dataTable->scripts() !!}
<script>
$(function () {
    var table = window.LaravelDataTables['assistant-capability-request-table'];

    $('#acr-status-filter, #acr-category-filter').select2({
        width: '100%',
        minimumResultsForSearch: Infinity
    });

    $('#acr-status-filter, #acr-category-filter').on('change', function () {
        if (table) {
            table.ajax.reload();
        }
    });

    var searchTimer = null;
    $('#datatable_search').on('keyup', function () {
        var value = this.value;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            if (table) {
                table.search(value).draw();
            }
        }, 300);
    });
});
function deleteCapabilityRequest(id) {
    Swal.fire({
        title: @json(__('¿Eliminar?')),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: @json(__('Eliminar')),
        cancelButtonText: @json(__('Cancelar')),
        customClass: { confirmButton: 'btn btn-danger', cancelButton: 'btn btn-label-secondary' },
        buttonsStyling: false
    }).then(function (result) {
        if (! result.isConfirmed) return;
        var form = document.getElementById('acr-delete-form');
        form.action = @json(url('assistant-capability-request')) + '/' + id;
        form.submit();
    });
}
</script>
@endsection

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Assistant capability backlog') }}</h4>
        <p class="text-muted">{{ __('Consultas que el assistant no pudo resolver con tools. No genera tools; prioriza trabajo de producto.') }}</p>
    </div>
    <div class="mt-3 mt-md-0">
        <a href="{{ route('assistant-capability-request.create') }}" class="btn btn-primary">
            <i class="ti ti-plus me-1"></i>{{ __('Reportar gap') }}
        </a>
    </div>
</div>

@if (session('success'))
<div class="alert alert-success alert-dismissible" role="alert">
    {{ session('success') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header"><h5 class="mb-0">{{ __('Top tools (30 días)') }}</h5></div>
            <div class="card-body">
                @forelse ($topTools as $row)
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <code>{{ $row->tool_name }}</code>
                        <span>{{ $row->total }}</span>
                    </div>
                @empty
                    <p class="text-muted mb-0">{{ __('Sin invocaciones aún.') }}</p>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header"><h5 class="mb-0">{{ __('Top fallos (30 días)') }}</h5></div>
            <div class="card-body">
                @forelse ($topFailures as $row)
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <code>{{ $row->tool_name }}</code>
                        <span class="text-danger">{{ $row->total }}</span>
                    </div>
                @empty
                    <p class="text-muted mb-0">{{ __('Sin fallos registrados.') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="row g-3 align-items-end mb-4">
            <div class="col-md-3">
                <label for="acr-status-filter" class="form-label">{{ __('Estado') }}</label>
                <select id="acr-status-filter" class="form-select select2">
                    <option value="all">{{ __('Todos') }}</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status->value }}">{{ $status->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label for="acr-category-filter" class="form-label">{{ __('Categoría') }}</label>
                <select id="acr-category-filter" class="form-select select2">
                    <option value="all">{{ __('Todas') }}</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->value }}">{{ $category->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4 ms-md-auto">
                <label class="form-label" for="datatable_search">{{ __('Buscar') }}</label>
                <div class="input-group input-group-merge">
                    <span class="input-group-text"><i class="ti ti-search"></i></span>
                    <input type="text" id="datatable_search" class="form-control" placeholder="{{ __('Buscar') }}">
                </div>
            </div>
        </div>
        {!! $dataTable->table(['class' => 'table table-hover']) !!}
    </div>
</div>

<form id="acr-delete-form" method="POST" class="d-none">
    @csrf
    @method('DELETE')
</form>
@endsection
