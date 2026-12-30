@extends('layouts/layoutMaster')

@section('title', __('Services'))

@section('vendor-style')
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css')}}">
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css')}}">
<link rel="stylesheet" href="{{asset('assets/vendor/libs/datatables-buttons-bs5/buttons.bootstrap5.css')}}">
<link rel="stylesheet" href="{{asset('assets/vendor/libs/select2/select2.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/@form-validation/umd/styles/index.min.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/animate-css/animate.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/sweetalert2/sweetalert2.css')}}" />

<link rel="stylesheet" href="{{asset('assets/vendor/libs/toastr/toastr.css')}}" />
<link rel="stylesheet" href="{{asset('assets/vendor/libs/animate-css/animate.css')}}" />
@endsection

@section('vendor-script')
<script src="{{asset('assets/vendor/libs/moment/moment.js')}}"></script>
<script src="{{asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js')}}"></script>
<script src="{{asset('assets/vendor/libs/select2/select2.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/bundle/popular.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/plugin-bootstrap5/index.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/@form-validation/umd/plugin-auto-focus/index.min.js')}}"></script>
<script src="{{asset('assets/vendor/libs/cleavejs/cleave.js')}}"></script>
<script src="{{asset('assets/vendor/libs/cleavejs/cleave-phone.js')}}"></script>
<script src="{{asset('assets/vendor/libs/sweetalert2/sweetalert2.js')}}"></script>

<script src="{{asset('assets/vendor/libs/toastr/toastr.js')}}"></script>
@endsection

@section('page-script')
<script src="{{asset('assets/js/ui-toasts.js')}}"></script>
@endsection

<style>
    .fade-out {
        opacity: 0;
        transition: opacity 0.5s ease-out;
    }
</style>

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Services') }}</h4>
        <p class="text-muted">{{ auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam) ? __('Services billed to your company') : __('Recurring purchases stay a proforma until the supplier invoice arrives. Each one needs a category for the projection.') }}</p>
    </div>
    @can('create', \App\Models\Service::class)
    <div class="mt-3 mt-md-0">
        <a href="{{ route('service.create') }}" class="btn btn-primary"><i class="ti ti-plus me-1"></i>{{ __('Create service') }}</a>
    </div>
    @endcan
</div>

@if(session('success'))
<div id="toast-container" class="toast-top-right">
    <div class="toast toast-success" aria-live="polite" style="display: block;">
        <div class="toast-message">{{ session('success') }}</div>
    </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
    var toastElement = document.getElementById('toast-container');
    var toast = new bootstrap.Toast(toastElement, {
        animation: true,
        delay: 1000,
        autohide: true
    });
    toast.show();
  });
</script>
@endif

<div class="row g-4 mb-4">
    <div class="col-sm-6 col-xl-3 d-flex">
        <div class="card h-100 w-100">
            <div class="card-body">
                <div class="d-flex align-items-start justify-content-between">
                    <div class="content-left">
                        <span>{{ __('Sales') }}</span>
                        <div class="d-flex align-items-end flex-nowrap mt-2">
                            <h3 class="mb-0 me-2 text-nowrap">{{ \App\Helpers\Helpers::formatDecimal($total_sell, 0) }}</h3>
                            <small class="text-nowrap me-2">{{ $reportingCurrency }}</small>
                            <small class="text-success text-nowrap">({{ number_format($percentage_sell, 0) }}%)</small>
                        </div>
                        <small>{{ __('Annual average') }}</small>
                    </div>
                    <span class="badge bg-label-success rounded p-2">
                        <i class="fas fa-chart-line ti-sm"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>

    @unless (auth()->user()->actsAsClientOnTeam(auth()->user()->currentTeam))
    <div class="col-sm-6 col-xl-3 d-flex">
        <div class="card h-100 w-100">
            <div class="card-body">
                <div class="d-flex align-items-start justify-content-between">
                    <div class="content-left">
                        <span>{{ __('Purchases') }}</span>
                        <div class="d-flex align-items-end flex-nowrap mt-2">
                            <h3 class="mb-0 me-2 text-nowrap">{{ \App\Helpers\Helpers::formatDecimal($total_buy, 0) }}</h3>
                            <small class="text-nowrap me-2">{{ $reportingCurrency }}</small>
                            <small class="text-danger text-nowrap">({{ number_format($percentage_buy, 0) }}%)</small>
                        </div>
                        <small>{{ __('Annual average') }}</small>
                    </div>
                    <span class="badge bg-label-primary rounded p-2">
                        <i class="fas fa-shopping-cart ti-sm"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3 d-flex">
        <div class="card h-100 w-100">
            <div class="card-body">
                <div class="d-flex align-items-start justify-content-between">
                    <div class="content-left">
                        <span>{{ __('Profit') }}</span>
                        <div class="d-flex align-items-end flex-nowrap mt-2">
                            <h3 class="mb-0 me-2 text-nowrap">{{ \App\Helpers\Helpers::formatDecimal($total_profit, 0) }}</h3>
                            <small class="text-nowrap me-2">{{ $reportingCurrency }}</small>
                            <small class="text-info text-nowrap">({{ number_format($percentage_profit, 0) }}%)</small>
                        </div>
                        <small>{{ __('Annual average') }}</small>
                    </div>
                    <span class="badge bg-label-info rounded p-2">
                        <i class="ti ti-currency-dollar ti-sm"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>
    @endunless

    <div class="col-sm-6 col-xl-3 d-flex">
        <div class="card h-100 w-100">
            <div class="card-body">
                <div class="d-flex align-items-start justify-content-between">
                    <div class="content-left">
                        <span>{{ __('Pending Services') }}</span>
                        <div class="d-flex align-items-end flex-nowrap mt-2">
                            <h3 class="mb-0 me-2 text-nowrap">{{ \App\Helpers\Helpers::formatDecimal($pending_value, 0) }}</h3>
                            <small class="text-nowrap me-2">{{ $reportingCurrency }}</small>
                            <small class="text-warning text-nowrap">({{ $pending_services }})</small>
                        </div>
                        <small>{{ __('Activación y suspensión') }}</small>
                    </div>
                    <span class="badge bg-label-warning rounded p-2">
                        <i class="ti ti-clock ti-sm"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        {{ $dataTable->table(['class' => 'table table-hover dt-responsive nowrap w-100']) }}
    </div>
</div>

<script>
    function deleteRecord(id, element) {
        Swal.fire({
            title: '{{ __("Are you sure you want to delete this record?") }}',
            text: '{{ __("This action cannot be undone") }}',
            icon: 'warning',
            showCloseButton: false,
            showCancelButton: false,
            confirmButtonColor: '#3085d6',
            confirmButtonText: '{{ __("Yes, delete") }}'
        }).then((result) => {
            if (result.isConfirmed) {
                fetch("{{ route('service.destroy', ['id' => ':ID']) }}".replace(':ID', id), {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    }
                }).then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok.');
                    }
                    return response.json();
                }).then(data => {
                    console.log('Response data:', data);

                    const toastHTML = `
                        <div id="toast-container" class="toast-top-right">
                            <div class="toast toast-success" aria-live="polite" style="display: block;">
                                <div class="toast-message">${data.success}</div>
                            </div>
                        </div>
                    `;
                    document.body.insertAdjacentHTML('beforeend', toastHTML);
                    var toastElement = document.getElementById('toast-container');
                    var toast = new bootstrap.Toast(toastElement, {
                        animation: true,
                        delay: 3000,
                        autohide: true
                    });
                    toast.show();

                    const row = element.closest('tr');
                    if (row) {
                        row.classList.add('fade-out');
                        row.addEventListener('transitionend', () => {
                            row.remove();
                        });
                    } else {
                        console.error('No se encontró la fila correspondiente.');
                    }
                }).catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Ha ocurrido un error al eliminar el registro', 'error');
                });
            }
        });
    }
</script>
@endsection

@push('scripts')
    {{ $dataTable->scripts(attributes: ['type' => 'module']) }}
@endpush

{{-- vendor scripts --}}
@section('vendor-script')
<script src="{{asset('vendors/data-tables/js/jquery.dataTables.min.js')}}"></script>
<script src="{{asset('vendors/data-tables/extensions/responsive/js/dataTables.responsive.min.js')}}"></script>
<script src="{{ asset('vendor/datatables/buttons.server-side.js') }}"></script>
<script src="{{asset('vendors/fullcalendar/lib/moment.min.js')}}"></script>
<script src="{{asset('js/moment/' . app()->getLocale() . '.js')}}"></script>
@endsection
