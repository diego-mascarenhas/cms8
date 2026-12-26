@extends('layouts/layoutMaster')

@section('title', $server->name)

@section('vendor-style')
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}" />
@endsection

@section('vendor-script')
    <script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
@endsection

@section('page-script')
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

@php
    $attributes = $detail['attributes'];
    $value = function (string $key) use ($attributes): string {
        $current = $attributes[$key] ?? null;

        return filled($current) ? (string) $current : '—';
    };
    $types = [
        'app' => 'Aplicación',
        'web' => 'Web',
        'loadbalancer' => 'Balanceador',
        'database' => 'Base de datos',
        'cache' => 'Caché',
        'worker' => 'Worker',
        'meilisearch' => 'Meilisearch',
    ];
    $monitorTypes = [
        'cpu_load' => 'CPU',
        'used_memory' => 'Memoria usada',
        'free_memory' => 'Memoria libre',
        'disk' => 'Disco',
    ];
    $alerting = collect($detail['monitors'] ?? [])->contains(fn ($monitor) => ($monitor['state'] ?? null) === 'ALERT');
@endphp

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3"><span class="text-muted fw-light">Servidores/</span> {{ $server->name }}</h4>
        <p class="text-muted">Detalle del servidor en Forge</p>
    </div>
    <div class="d-flex align-items-center flex-wrap gap-2">
        <form method="POST" action="{{ route('server.reboot', $server->id) }}"
            data-name="{{ $server->name }}"
            data-ip="{{ $server->ip }}"
            onsubmit="return confirmForgeReboot(this)">
            @csrf
            <button class="btn btn-label-danger waves-effect" type="submit">
                <i class="ti ti-refresh me-1"></i> Reiniciar
            </button>
        </form>
        <a href="https://forge.laravel.com/{{ config('services.forge.organization') }}/servers/{{ $server->external_id }}"
            class="btn btn-label-primary waves-effect waves-light" target="_blank" rel="noopener">
            <i class="ti ti-external-link me-1"></i> Abrir en Forge
        </a>
        <a href="{{ route('server.index') }}" class="btn btn-label-secondary waves-effect waves-light">
            <i class="ti ti-arrow-left me-1"></i> Volver
        </a>
    </div>
</div>

@if (session('error'))
    <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
@endif
@if (session('success'))
    <div class="alert alert-success" role="status">{{ session('success') }}</div>
@endif
@if ($forgeError)
    <div class="alert alert-danger" role="alert">{{ $forgeError }}</div>
@endif
@if ($alerting)
    <div class="alert alert-danger" role="alert">Este servidor tiene alertas activas.</div>
@endif

<div class="row">
    <div class="col-md-6">
        <div class="card mb-4">
            <h5 class="card-header">Servidor</h5>
            <div class="card-body">
                <table class="table">
                    <tr><th>Nombre</th><td>{{ $server->name }}</td></tr>
                    <tr><th>Estado</th><td><span class="badge bg-label-{{ $server->status_id->color() }}">{{ $server->status_id->name() }}</span></td></tr>
                    <tr><th>Tipo</th><td>{{ $types[$attributes['type'] ?? ''] ?? $value('type') }}</td></tr>
                    <tr><th>Proveedor</th><td>{{ $value('provider') }}</td></tr>
                    <tr><th>Región</th><td>{{ $value('region') }}</td></tr>
                    <tr><th>Tamaño</th><td>{{ $value('size') }}</td></tr>
                    <tr><th>Ubuntu</th><td>{{ $value('ubuntu_version') }}</td></tr>
                    <tr><th>Zona horaria</th><td>{{ $value('timezone') }}</td></tr>
                    <tr><th>Listo</th><td>{{ ($attributes['is_ready'] ?? false) === true ? 'Sí' : 'No' }}</td></tr>
                    <tr><th>Conexión</th><td>{{ $value('connection_status') }}</td></tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card mb-4">
            <h5 class="card-header">Red y servicios</h5>
            <div class="card-body">
                <table class="table">
                    <tr><th>IP pública</th><td class="text-end">{{ $server->ip ?: '—' }}</td></tr>
                    <tr><th>Reverso</th><td>{{ $server->server_url ?: '—' }}</td></tr>
                    <tr><th>IP privada</th><td class="text-end">{{ $value('private_ip_address') }}</td></tr>
                    <tr><th>Puerto SSH</th><td class="text-end">{{ $value('ssh_port') }}</td></tr>
                    <tr><th>PHP</th><td>{{ $value('php_version') }}</td></tr>
                    <tr><th>PHP CLI</th><td>{{ $value('php_cli_version') }}</td></tr>
                    <tr><th>OPcache</th><td>{{ $value('opcache_status') }}</td></tr>
                    <tr><th>Base de datos</th><td>{{ $value('database_type') }}</td></tr>
                    <tr><th>Estado de la base</th><td>{{ $value('db_status') }}</td></tr>
                    <tr><th>Redis</th><td>{{ $value('redis_status') }}</td></tr>
                    <tr><th>ID en Forge</th><td>{{ $server->external_id }}</td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">Alertas</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Monitor</th>
                    <th>Condición</th>
                    <th>Estado</th>
                    <th>Desde</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['monitors'] as $monitor)
                    <tr>
                        <td>{{ $monitorTypes[$monitor['type']] ?? $monitor['type'] }}</td>
                        <td>
                            {{ ($monitor['operator'] ?? '') === 'lte' ? '≤' : '≥' }}
                            {{ $monitor['threshold'] !== null ? $monitor['threshold'].'%' : '—' }}
                            @if ($monitor['minutes'])
                                <small class="text-muted">durante {{ $monitor['minutes'] }} min</small>
                            @endif
                        </td>
                        <td>
                            <span class="badge bg-label-{{ ($monitor['state'] ?? '') === 'ALERT' ? 'danger' : 'success' }}">
                                {{ ($monitor['state'] ?? '') === 'ALERT' ? 'Alerta' : 'OK' }}
                            </span>
                        </td>
                        <td>{{ $monitor['state_changed_at'] ? \Illuminate\Support\Carbon::parse($monitor['state_changed_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-muted">No hay monitores en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">Sitios</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Sitio</th>
                    <th>Estado</th>
                    <th>PHP</th>
                    <th>HTTPS</th>
                    <th>Repositorio</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['sites'] as $site)
                    <tr>
                        <td>
                            @if ($site['url'])
                                <a href="{{ $site['url'] }}" target="_blank" rel="noopener">{{ $site['name'] }}</a>
                            @else
                                {{ $site['name'] }}
                            @endif
                        </td>
                        <td>{{ $site['status'] ?: '—' }}</td>
                        <td>{{ $site['php_version'] ?: '—' }}</td>
                        <td>{{ $site['https'] ? 'Sí' : 'No' }}</td>
                        <td>
                            {{ $site['repository'] ?: '—' }}
                            @if ($site['branch'])
                                <small class="d-block text-muted">{{ $site['branch'] }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-muted">No hay sitios en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
