@php
    $suggestionTeam = auth()->user()?->currentTeam;
    $guide = app(\App\Services\AssistantConversationGuideService::class)->forTeam(
        $suggestionTeam?->id,
        null,
        $suggestionTeam?->name,
    );
@endphp
{{-- Same opening and root suggestions as the Axis agent (AssistantConversationGuideService). --}}
<div class="mb-3 d-flex justify-content-start">
    <div class="bg-label-primary rounded p-3 shadow-sm" style="max-width: 85%;">
        <p class="mb-0 small text-body">{{ app(\App\Services\AssistantConversationGuideService::class)->welcomeMessage() }}</p>
    </div>
</div>
<div class="assistant-empty-suggestions">
    <p class="small fw-medium mb-1">{{ $guide['title'] }}</p>
    <p class="text-muted small mb-2">{{ $guide['copy'] }}</p>
    <div class="d-flex flex-column align-items-start gap-1">
        @foreach ($guide['items'] as $item)
            <button
                type="button"
                class="btn btn-sm btn-label-secondary text-start assistant-suggestion-example"
                data-prompt="{{ $item['message'] }}"
            >{{ $item['label'] }}</button>
        @endforeach
    </div>
</div>
