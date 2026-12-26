<div class="d-flex justify-content-center align-items-center">
    @if ($server->provider === 'forge' && $server->external_id && auth()->user()->hasRole('root'))
        <form method="POST" action="{{ route('server.reboot', $server->id) }}"
            data-server="{{ $server->name }} ({{ $server->ip }})"
            onsubmit="if (!confirm('¿Reiniciar ' + this.dataset.server + '? Se interrumpirán sus servicios.')) return false; this.querySelector('button').disabled = true;">
            @csrf
            <button class="btn btn-sm btn-label-danger" type="submit"><i class="ti ti-refresh me-1"></i>Reiniciar</button>
        </form>
    @else
        <a href="{{ route('server.show', $server->id) }}" class="text-body" aria-label="Ver servidor"><i class="ti ti-eye ti-sm me-2"></i></a>
    @endif
</div>
