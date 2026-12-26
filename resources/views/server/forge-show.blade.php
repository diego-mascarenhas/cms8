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

        window.confirmForgePhpUpdate = function (form) {
            if (form.dataset.confirmed === '1') {
                return true;
            }

            Swal.fire({
                title: '¿Actualizar PHP ' + form.dataset.version + '?',
                text: 'PHP-FPM se reiniciará unos segundos en ' + form.dataset.name + '.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, actualizar',
                cancelButtonText: 'Cancelar',
                buttonsStyling: false,
                focusCancel: true,
                customClass: {
                    confirmButton: 'btn btn-warning me-2',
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

        return filled($current) ? (string) $current : '';
    };
    $monitorTypes = [
        'cpu_load' => 'CPU',
        'used_memory' => 'Memoria usada',
        'free_memory' => 'Memoria libre',
        'disk' => 'Disco',
    ];
    $alerting = collect($detail['monitors'] ?? [])->contains(fn ($monitor) => ($monitor['state'] ?? null) === 'ALERT');
    $rebootRequired = ($detail['reboot_required'] ?? false) === true;
    $phpUpdates = $detail['php_updates'] ?? [];
    $phpVersions = $detail['php_versions'] ?? [];
    $when = function (?string $value): string {
        return filled($value) ? \Illuminate\Support\Carbon::parse($value)->timezone(config('app.timezone'))->format('d/m/Y H:i') : '';
    };
    $queueStatuses = [
        'running' => 'En ejecución',
        'starting' => 'Iniciando',
        'restarting' => 'Reiniciando',
        'stopping' => 'Deteniendo',
        'stopped' => 'Detenida',
        'fatal' => 'Error',
    ];
    $jobStatuses = [
        'installed' => 'Instalado',
        'installing' => 'Instalando',
        'uninstalling' => 'Desinstalando',
    ];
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
@if ($rebootRequired)
    <div class="alert alert-warning d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2" role="alert">
        <span>Este servidor necesita reiniciarse para aplicar actualizaciones del sistema.</span>
        <form method="POST" action="{{ route('server.reboot', $server->id) }}"
            data-name="{{ $server->name }}"
            data-ip="{{ $server->ip }}"
            onsubmit="return confirmForgeReboot(this)">
            @csrf
            <button class="btn btn-warning waves-effect" type="submit">Reiniciar ahora</button>
        </form>
    </div>
@endif
@if ($phpUpdates !== [])
    <div class="alert alert-warning" role="alert">
        <div class="d-flex flex-column gap-2">
            <span>Hay actualizaciones de PHP disponibles.</span>
            <div class="d-flex flex-wrap gap-2">
                @foreach ($phpUpdates as $phpUpdate)
                    <form method="POST" action="{{ route('server.php-update', [$server->id, $phpUpdate['id']]) }}"
                        data-name="{{ $server->name }}"
                        data-version="{{ $phpUpdate['version'] }}"
                        onsubmit="return confirmForgePhpUpdate(this)">
                        @csrf
                        <button class="btn btn-warning waves-effect" type="submit">Actualizar PHP {{ $phpUpdate['version'] }}</button>
                    </form>
                @endforeach
            </div>
        </div>
    </div>
@endif

<div class="row">
    <div class="col-md-6">
        <div class="card mb-4">
            <h5 class="card-header">Servidor</h5>
            <div class="card-body">
                <table class="table">
                    <tr><th>Nombre</th><td>{{ $server->name }}</td></tr>
                    <tr><th>Estado</th><td><span class="badge bg-label-{{ $server->status_id->color() }}">{{ $server->status_id->name() }}</span></td></tr>
                    <tr><th>Tipo</th><td>{{ \App\Models\Server::forgeTypeName(is_string($attributes['type'] ?? null) ? $attributes['type'] : null) }}</td></tr>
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
                    <tr><th>IP pública</th><td class="text-end">{{ $server->ip }}</td></tr>
                    <tr><th>Reverso</th><td>{{ $server->server_url }}</td></tr>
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
    <h5 class="card-header">PHP</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Versión</th>
                    <th>Parche</th>
                    <th>Paquete</th>
                    <th class="text-center">Estado</th>
                    <th class="text-center">Acción</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($phpVersions as $phpVersion)
                    <tr>
                        <td>{{ $phpVersion['version'] }}</td>
                        <td>{{ $phpVersion['patch_version'] }}</td>
                        <td>{{ $phpVersion['package_version'] }}</td>
                        <td class="text-center">
                            @if ($phpVersion['update_available'])
                                <span class="badge bg-label-warning">Actualización disponible</span>
                            @elseif ($phpVersion['status'])
                                <span class="badge bg-label-{{ $phpVersion['status'] === 'installed' ? 'success' : 'secondary' }}">
                                    {{ $jobStatuses[$phpVersion['status']] ?? $phpVersion['status'] }}
                                </span>
                            @endif
                        </td>
                        <td class="text-center">
                            @if ($phpVersion['update_available'])
                                <form method="POST" action="{{ route('server.php-update', [$server->id, $phpVersion['id']]) }}"
                                    class="d-inline-flex"
                                    data-name="{{ $server->name }}"
                                    data-version="{{ $phpVersion['version'] }}"
                                    onsubmit="return confirmForgePhpUpdate(this)">
                                    @csrf
                                    <button class="btn btn-sm btn-warning" type="submit">Actualizar</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-muted">No hay versiones de PHP en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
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
                    <th class="text-center">Estado</th>
                    <th>Desde</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['monitors'] as $monitor)
                    <tr>
                        <td>{{ $monitorTypes[$monitor['type']] ?? $monitor['type'] }}</td>
                        <td>
                            {{ ($monitor['operator'] ?? '') === 'lte' ? '≤' : '≥' }}
                            {{ $monitor['threshold'] !== null ? $monitor['threshold'].'%' : '' }}
                            @if ($monitor['minutes'])
                                <small class="text-muted">durante {{ $monitor['minutes'] }} min</small>
                            @endif
                        </td>
                        <td class="text-center">
                            <span class="badge bg-label-{{ ($monitor['state'] ?? '') === 'ALERT' ? 'danger' : 'success' }}">
                                {{ ($monitor['state'] ?? '') === 'ALERT' ? 'Alerta' : 'OK' }}
                            </span>
                        </td>
                        <td>{{ $when($monitor['state_changed_at'] ?? null) }}</td>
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
                    <th class="text-center">HTTPS</th>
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
                        <td>{{ $site['status'] }}</td>
                        <td>{{ $site['php_version'] }}</td>
                        <td class="text-center">{{ $site['https'] ? 'Sí' : 'No' }}</td>
                        <td>
                            {{ $site['repository'] }}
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

<div class="card mb-4">
    <h5 class="card-header">Colas</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Comando</th>
                    <th>Usuario</th>
                    <th>Directorio</th>
                    <th class="text-end">Procesos</th>
                    <th class="text-center">Estado</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['queues'] ?? [] as $queue)
                    <tr>
                        <td>{{ $queue['command'] }}</td>
                        <td>{{ $queue['user'] }}</td>
                        <td>{{ $queue['directory'] }}</td>
                        <td class="text-end">{{ $queue['processes'] }}</td>
                        <td class="text-center">
                            @if ($queue['status'])
                                <span class="badge bg-label-{{ $queue['status'] === 'running' ? 'success' : ($queue['status'] === 'fatal' ? 'danger' : 'secondary') }}">
                                    {{ $queueStatuses[$queue['status']] ?? $queue['status'] }}
                                </span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-muted">No hay colas en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">Schedulers</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Nombre</th>
                    <th>Comando</th>
                    <th>Frecuencia</th>
                    <th>Usuario</th>
                    <th class="text-center">Estado</th>
                    <th>Próxima</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['schedulers'] ?? [] as $scheduler)
                    <tr>
                        <td>{{ $scheduler['name'] }}</td>
                        <td>
                            {{ $scheduler['command'] }}
                            @if ($scheduler['cron'])
                                <small class="d-block text-muted">{{ $scheduler['cron'] }}</small>
                            @endif
                        </td>
                        <td>{{ $scheduler['frequency'] }}</td>
                        <td>{{ $scheduler['user'] }}</td>
                        <td class="text-center">
                            @if ($scheduler['status'])
                                <span class="badge bg-label-{{ $scheduler['status'] === 'installed' ? 'success' : 'secondary' }}">
                                    {{ $jobStatuses[$scheduler['status']] ?? $scheduler['status'] }}
                                </span>
                            @endif
                        </td>
                        <td>{{ $when($scheduler['next_run_time'] ?? null) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-muted">No hay schedulers en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">Backups</h5>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Nombre</th>
                    <th>Destino</th>
                    <th>Programación</th>
                    <th class="text-end">Retención</th>
                    <th class="text-center">Estado</th>
                    <th>Próxima</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detail['backups'] ?? [] as $backup)
                    <tr>
                        <td>{{ $backup['name'] }}</td>
                        <td>
                            {{ $backup['bucket'] }}
                            @if ($backup['directory'] || $backup['provider'])
                                <small class="d-block text-muted">{{ collect([$backup['provider'], $backup['directory']])->filter()->implode(' · ') }}</small>
                            @endif
                        </td>
                        <td>{{ $backup['schedule'] }}</td>
                        <td class="text-end">{{ $backup['retention'] !== null ? $backup['retention'].' días' : '' }}</td>
                        <td class="text-center">
                            @if ($backup['status'])
                                <span class="badge bg-label-{{ $backup['status'] === 'installed' ? 'success' : 'secondary' }}">
                                    {{ $jobStatuses[$backup['status']] ?? $backup['status'] }}
                                </span>
                            @endif
                        </td>
                        <td>{{ $when($backup['next_run_time'] ?? null) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-muted">No hay backups en este servidor.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
