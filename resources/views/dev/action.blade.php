<div class="d-flex justify-content-center align-items-center gap-2">
    <a class="text-body" href="{{ route('dev.issues.show', $issue['id']) }}" title="Ver informe" aria-label="Ver informe de {{ $issue['shortId'] }}">
        <i class="ti ti-eye ti-sm"></i>
    </a>
    <button type="button" class="btn btn-link text-body p-0" data-copy-report="{{ route('dev.issues.download', $issue['id']) }}"
        title="Copiar Markdown" aria-label="Copiar Markdown de {{ $issue['shortId'] }}">
        <i class="ti ti-copy ti-sm"></i>
    </button>
    @can('dev.resolve')
        <form method="POST" action="{{ route('dev.issues.resolve', $issue['id']) }}" class="d-flex" data-resolve-issue="{{ $issue['shortId'] }}">
            @csrf
            @method('PUT')
            <button type="submit" class="btn btn-link text-success p-0" title="Marcar como resuelta" aria-label="Marcar {{ $issue['shortId'] }} como resuelta">
                <i class="ti ti-circle-check ti-sm"></i>
            </button>
        </form>
    @endcan
</div>
