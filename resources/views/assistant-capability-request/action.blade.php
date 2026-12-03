<div class="d-flex justify-content-center align-items-center">
    <a href="{{ route('assistant-capability-request.show', $row) }}" class="text-body" title="{{ __('Ver') }}">
        <i class="ti ti-eye ti-sm me-2"></i>
    </a>
    <a href="javascript:;" class="text-danger" onclick="deleteCapabilityRequest({{ $row->id }})" title="{{ __('Eliminar') }}">
        <i class="ti ti-trash ti-sm"></i>
    </a>
</div>
