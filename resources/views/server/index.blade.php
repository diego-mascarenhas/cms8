@extends('layouts/layoutMaster')

@section('title', 'Servidores')

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-buttons-bs5/buttons.bootstrap5.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/toastr/toastr.css') }}" />
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/moment/moment.js') }}"></script>
    <script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
    <script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
    <script src="{{ asset('assets/vendor/libs/toastr/toastr.js') }}"></script>
@endsection

@section('page-script')
    <script src="{{ asset('assets/js/ui-toasts.js') }}"></script>
    <script>
        window.confirmForgeReboot = function (form) {
            if (form.dataset.confirmed === '1') {
                return true;
            }

            Swal.fire({
                title: '¿Reiniciar ' + form.dataset.name + '?',
                text: 'Se interrumpirán los servicios de ' + form.dataset.ip + '.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, reiniciar',
                cancelButtonText: 'Cancelar',
                buttonsStyling: false,
                focusCancel: true,
                customClass: {
                    confirmButton: 'btn btn-danger me-2',
                    cancelButton: 'btn btn-label-secondary'
                }
            }).then(function (result) {
                if (! result.isConfirmed) {
                    return;
                }

                form.dataset.confirmed = '1';
                form.querySelector('button').disabled = true;
                form.submit();
            });

            return false;
        };
    </script>
@endsection

<style>
    .fade-out {
        opacity: 0;
        transition: opacity 0.5s ease-out;
    }
</style>

@section('content')
    <!-- Título y botón de agregar -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
        <div class="d-flex flex-column justify-content-center">
            <h4 class="mb-1 mt-3">Administración de Servidores</h4>
            <p class="text-muted">Gestiona tus servidores</p>
        </div>
        <div class="mt-3 mt-md-0 d-flex align-items-center flex-wrap gap-2">
            @if (auth()->user()->hasRole('root'))
                <form method="POST" action="{{ route('server.sync-forge') }}" class="d-inline-flex m-0">
                    @csrf
                    <button class="btn btn-label-primary waves-effect waves-light" type="submit">
                        <i class="ti ti-refresh me-1"></i> Sincronizar Forge
                    </button>
                </form>
            @endif
            <a href="{{ route('server.create') }}" class="btn btn-primary waves-effect waves-light">
                <i class="ti ti-plus me-1"></i>
                Agregar Servidor
            </a>
        </div>
    </div>

    @if (session('error'))
        <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
    @endif
    @if (auth()->user()->hasRole('root'))
        @php
            $forgeServers = \App\Models\Server::query()->where('provider', 'forge')->get();
            $alertingServers = $forgeServers->filter(fn ($server) => collect($server->data['monitors'] ?? [])->contains(fn ($monitor) => ($monitor['state'] ?? null) === 'ALERT'));
            $rebootServers = $forgeServers->filter(fn ($server) => ($server->data['reboot_required'] ?? false) === true);
            $phpUpdateServers = $forgeServers->filter(fn ($server) => collect($server->data['php_updates'] ?? [])->isNotEmpty());
        @endphp
        @if ($alertingServers->isNotEmpty())
            <div class="alert alert-danger" role="alert">
                Alertas activas en {{ $alertingServers->pluck('name')->join(', ', ' y ') }}.
            </div>
        @endif
        @if ($rebootServers->isNotEmpty())
            <div class="alert alert-warning" role="alert">
                Reinicio pendiente en {{ $rebootServers->pluck('name')->join(', ', ' y ') }}.
            </div>
        @endif
        @if ($phpUpdateServers->isNotEmpty())
            <div class="alert alert-warning" role="alert">
                Actualización de PHP pendiente en {{ $phpUpdateServers->pluck('name')->join(', ', ' y ') }}.
            </div>
        @endif
    @endif
    @if (session('success'))
        <div id="toast-container" class="toast-top-right">
            <div class="toast toast-success" aria-live="polite" style="display: block;">
                <div class="toast-client">{{ session('success') }}</div>
            </div>
        </div>

        <script>
            document.addEventListener('DOMContentLoaded', function() {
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

    <div class="card">
        <div class="card-body">
            {{ $dataTable->table(['class' => 'table table-hover dt-responsive nowrap w-100']) }}
        </div>
    </div>
@endsection

@push('scripts')
    {{ $dataTable->scripts(attributes: ['type' => 'module']) }}
@endpush