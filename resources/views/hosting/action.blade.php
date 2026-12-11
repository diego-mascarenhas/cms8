<div class="d-flex justify-content-center align-items-center gap-2">
    <span class="d-inline-flex justify-content-center align-items-center" style="width:1.25rem">
        @if (! empty($enterpriseId))
            <a href="{{ route('client.show', $enterpriseId) }}" class="text-body" title="{{ $enterpriseName }}">
                <i class="ti ti-building ti-sm"></i>
            </a>
        @endif
    </span>
    <span class="d-inline-flex justify-content-center align-items-center" style="width:1.25rem">
        <a href="{{ route('domain.show', $id) }}" class="text-body"><i class="ti ti-eye ti-sm"></i></a>
    </span>
    <span class="d-inline-flex justify-content-center align-items-center" style="width:1.25rem">
        <a href="{{ route(Route::has('hosting.edit') ? 'hosting.edit' : 'domain.edit', $id) }}" class="text-body"><i class="ti ti-edit ti-sm"></i></a>
    </span>
</div> 