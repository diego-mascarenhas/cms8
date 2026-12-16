<div class="d-inline-flex flex-nowrap justify-content-center align-items-center gap-2">
    <span class="w-px-20 flex-shrink-0">
        @can('view', $contact)
            <a href="{{ route('contact.show', $contact->id) }}" class="text-body" title="{{ __('View') }}"><i class="ti ti-eye ti-sm"></i></a>
        @endcan
    </span>
    @if ($contact->trashed())
        <div class="w-px-20 flex-shrink-0">
            @can('update', $contact)
                <form method="POST" action="{{ route('contact.restore', $contact->id) }}" class="d-inline" onsubmit="return confirm('El contacto vuelve al listado.');">
                    @csrf
                    <button type="submit" class="btn btn-link text-body p-0" title="Restaurar">
                        <i class="ti ti-arrow-back-up ti-sm"></i>
                    </button>
                </form>
            @endcan
        </div>
    @else
        <span class="w-px-20 flex-shrink-0">
            <a href="javascript:;" class="text-body edit-sentiment" data-id="{{ $contact->id }}"><i class="ti ti-mood-happy ti-sm"></i></a>
        </span>
        <span class="w-px-20 flex-shrink-0">
            @php($chatUrl = $contact->chatIndexUrl())
            @if ($chatUrl && (auth()->user()->can('chat.list') || auth()->user()->hasAnyRole(['admin', 'collaborator', 'developer', 'technical', 'marketing'])))
                <a href="{{ $chatUrl }}" class="text-body" title="{{ __('Chat') }}"><i class="ti ti-message-chatbot ti-sm"></i></a>
            @endif
        </span>
        @if (auth()->user()->currentTeam?->hasModule('list60'))
            <span class="w-px-20 flex-shrink-0">
                @can('update', $contact)
                    @if ($contact->list60)
                        <span class="text-success"><i class="ti ti-list-check ti-sm"></i></span>
                    @else
                        <a href="#" class="text-body" onclick="addToList({{ $contact->id }}, this)"><i class="ti ti-list-check ti-sm"></i></a>
                    @endif
                @endcan
            </span>
        @endif
    @endif
</div>
