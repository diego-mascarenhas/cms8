<div class="d-flex justify-content-center align-items-center">
    <a href="{{ route('server.show', $server->id) }}" class="text-body" aria-label="Ver servidor">
        <i class="ti ti-eye ti-sm me-2"></i>
    </a>
    @if ($server->provider === 'forge' && $server->external_id && auth()->user()->hasRole('root'))
        <form method="POST" action="{{ route('server.reboot', $server->id) }}"
            class="d-inline-flex align-items-center m-0"
            data-name="{{ $server->name }}"
            data-ip="{{ $server->ip }}"
            onsubmit="return confirmForgeReboot(this)">
            @csrf
            <button class="border-0 bg-transparent p-0 text-danger" type="submit" title="Reiniciar" aria-label="Reiniciar">
                <i class="ti ti-refresh ti-sm"></i>
            </button>
        </form>
    @endif
</div>
