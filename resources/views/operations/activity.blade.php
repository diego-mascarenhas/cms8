@extends('layouts/layoutMaster')

@section('title', __('Actividad'))

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
@endsection

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Actividad') }}</h4>
        <p class="text-muted mb-0">{{ __('Embudo, WhatsApp, email y el resto de canales. También quién del equipo lo hizo.') }}</p>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-md-3">
                <label for="activity-channel-filter" class="form-label mb-1">{{ __('Canal') }}</label>
                <select id="activity-channel-filter" class="form-select">
                    <option value="all">{{ __('Todos') }}</option>
                    @foreach ($channels ?? [] as $channel)
                        <option value="{{ $channel }}">{{ $channel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-6 col-md-3">
                <label for="activity-funnel-filter" class="form-label mb-1">{{ __('Embudo') }}</label>
                <select id="activity-funnel-filter" class="form-select">
                    <option value="all">{{ __('Todos') }}</option>
                    @foreach ($funnels ?? [] as $funnel)
                        <option value="{{ $funnel }}">{{ $funnel }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        {!! $dataTable->table(['class' => 'table table-hover']) !!}
    </div>
</div>

<style>
    #activity-table td.activity-detail {
        max-width: 28rem;
    }

    #activity-table .activity-detail-text {
        display: inline-block;
        max-width: 22rem;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        vertical-align: bottom;
    }
</style>
@endsection

@push('scripts')
    {!! $dataTable->scripts() !!}
    <script>
        document.querySelectorAll('#activity-channel-filter, #activity-funnel-filter').forEach(function (select) {
            select.addEventListener('change', function () {
                if (window.LaravelDataTables && window.LaravelDataTables['activity-table']) {
                    window.LaravelDataTables['activity-table'].ajax.reload();
                }
            });
        });
    </script>
@endpush
