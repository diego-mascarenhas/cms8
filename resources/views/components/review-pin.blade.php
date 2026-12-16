@props(['target', 'header' => false, 'pinned' => null])
@if ((isset($reviewInbox) || isset($pinned)) && $target->exists && \App\Enums\ReviewTarget::canView(auth()->user(), $target))
    @php
        $type = \App\Enums\ReviewTarget::forModel($target);
        $pinned ??= isset($reviewInbox['pins'][$type->model().':'.$target->id]);
        $label = $pinned ? 'Ver revisión' : 'Marcar para revisión';
    @endphp
    <button type="button" @class(['btn', 'btn-sm' => !$header, 'btn-icon', $pinned ? 'btn-label-primary' : 'btn-text-secondary', 'shadow-none' => $header])
        data-review-open="{{ route('reviews.create', [$type->value, $target->id]) }}"
        data-review-pin aria-pressed="{{ $pinned ? 'true' : 'false' }}"
        aria-label="{{ $label }}: {{ $type->title($target) }}"
        title="{{ $pinned ? $label : 'Marcar para revisión · Mayús + clic para fijar sin nota' }}">
        <i @class(['ti ti-pin', 'ti-sm' => !$header]) aria-hidden="true"></i>
    </button>
    @if (!request()->ajax())
        @once
            @push('scripts')
                @include('review.editor')
            @endpush
        @endonce
    @endif
@endif
