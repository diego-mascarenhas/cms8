<div class="card mb-4">
    <h5 class="card-header d-flex align-items-center">
        <i class="ti ti-eye me-2"></i>
        {{ __('team_settings.vision_assistant.title') }}
    </h5>
    <div class="card-body">
        <p class="text-muted small mb-4">
            {{ __('team_settings.vision_assistant.intro') }}
        </p>
        <form method="post" action="{{ route('team-settings.chat.vision-assistant', $team) }}">
            @csrf
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="vision_assistant_prompt_key">{{ __('team_settings.vision_assistant.prompt_label') }}</label>
                    <select name="prompt_key" id="vision_assistant_prompt_key" class="form-select select2">
                        <option value="">{{ __('team_settings.vision_assistant.prompt_empty') }}</option>
                        @foreach($visionAssistantPromptOptions ?? [] as $option)
                            <option value="{{ $option['key'] }}" @selected(($visionAssistantSelectedKey ?? '') === $option['key'])>
                                {{ $option['label'] }}
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">{{ __('team_settings.vision_assistant.prompt_help') }}</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="vision_assistant_funnel_id">{{ __('team_settings.vision_assistant.funnel_label') }}</label>
                    <select name="funnel_id" id="vision_assistant_funnel_id" class="form-select select2">
                        <option value="">{{ __('team_settings.vision_assistant.funnel_empty') }}</option>
                        @foreach($visionAssistantFunnelOptions ?? [] as $funnel)
                            <option value="{{ $funnel['id'] }}" @selected((int) ($visionAssistantSelectedFunnelId ?? 0) === (int) $funnel['id'])>
                                {{ $funnel['name'] }}
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">{{ __('team_settings.vision_assistant.funnel_help') }}</div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary">
                        <i class="ti ti-check me-1"></i>{{ __('team_settings.vision_assistant.save') }}
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
