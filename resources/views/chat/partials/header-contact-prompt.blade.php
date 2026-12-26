@php
    $saveUrl = isset($sharedThread)
        ? route('chat.shared.assistant', [$sharedThread['workspace'], $sharedThread['source'], $sharedThread['number'], $selectedPhone])
        : route('chat.whatsapp-contact-assistant');
    $pinned = $threadAssistant['prompt_key'];
    $selected = $threadAssistant['assistant_contact_enabled'] ? ($pinned ?: '__auto__') : '__off__';
    $default = $threadAssistant['default_prompt_key'];
    $prompts = collect($threadAssistant['prompts']);
    $defaultLabel = $prompts->firstWhere('key', $default)['section_label'] ?? null;
    $automatic = match ($default) {
        \App\Services\TeamSiteAssistantPromptService::OFF_KEY => __('Sin asistente (no responde por defecto)'),
        \App\Services\TeamSiteAssistantPromptService::FORCE_OFF_KEY => __('Sin asistente (también conversaciones existentes)'),
        default => $defaultLabel ? __('Router automático').' · '.$defaultLabel : __('Router automático (sin prompt fijo)'),
    };
    $options = ['__off__' => __('Sin asistente'), '__auto__' => $automatic];
    $catalog = isset($sharedThread) ? collect() : collect($siteAssistantCatalog)->pluck('items')->flatten(1);
    $bySection = $catalog->keyBy('section_key');
    $sections = [];
    foreach ($prompts as $prompt) {
        $section = Str::after($prompt['key'], ':');
        $sections[$section] = true;
        if ($prompt['key'] === $pinned || ($prompt['audience'] !== 'team' && !in_array($section, ['general', 'citas_y_ventas'], true))) {
            $options[$prompt['key']] = $bySection->get($section)['label'] ?? $prompt['section_label'];
        }
    }
    foreach ($catalog as $item) {
        if (!isset($sections[$item['section_key']]) && $item['audience'] !== 'team' && !in_array($item['section_key'], ['general', 'citas_y_ventas'], true)) {
            $options[$item['key']] = $item['label'];
        }
    }
    if ($pinned) {
        $options[$pinned] ??= $pinned;
    }
@endphp
<div class="flex-grow-1 min-w-0 text-start" data-prompt-url="{{ $saveUrl }}" data-phone="{{ $selectedPhone }}">
    <x-input-select id="chat-contact-prompt" :aria-label="__('Elegí un prompt')" :options="$options" :value="$selected" :allow-clear="false" />
</div>
