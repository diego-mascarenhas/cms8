@if (! auth()->user()->seesFullContactProfile())
    <div class="card">
        <div class="card-body">
            <p class="text-muted mb-0">Directorio: nombre, email, teléfono y empresa. Sin historial CRM ni facturación.</p>
        </div>
    </div>
@else
<div class="row g-4">
    <div class="col-lg-8">
        @if (! empty($stripeData['metrics']))
        <div class="row g-4 mb-4">
            <!-- CAC Card -->
            <div class="col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-2">
                            <div class="avatar flex-shrink-0 me-3">
                                <span class="avatar-initial rounded bg-label-danger">
                                    <i class="ti ti-credit-card"></i>
                                </span>
                            </div>
                            <span>CAC</span>
                        </div>
                        <h6 class="card-title mb-1">Coste de adquisición</h6>
                        <h4 class="card-title mb-1">{{ $stripeData['metrics']['cac'] ?? '0.00' }} {{ data_get($stripeData, 'metrics.currency', 'EUR') }}</h4>
                        @if(isset($stripeData['metrics']['cac_trend']))
                            <small class="{{ $stripeData['metrics']['cac_trend'] > 0 ? 'text-danger' : 'text-success' }} fw-semibold">
                                <i class="ti ti-arrow-{{ $stripeData['metrics']['cac_trend'] > 0 ? 'up' : 'down' }}-right"></i>
                                {{ abs($stripeData['metrics']['cac_trend']) }}%
                            </small>
                        @else
                            <small class="text-muted fw-semibold">Sin datos previos</small>
                        @endif
                    </div>
                </div>
            </div>

            <!-- LTV Card -->
            <div class="col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-2">
                            <div class="avatar flex-shrink-0 me-3">
                                <span class="avatar-initial rounded bg-label-success">
                                    <i class="ti ti-currency-dollar"></i>
                                </span>
                            </div>
                            <span>LTV</span>
                        </div>
                        <h6 class="card-title mb-1">Valor de vida</h6>
                        <h4 class="card-title mb-1">{{ $stripeData['metrics']['ltv'] ?? '0.00' }} {{ data_get($stripeData, 'metrics.currency', 'EUR') }}</h4>
                        @if(isset($stripeData['metrics']['ltv_trend']))
                            <small class="{{ $stripeData['metrics']['ltv_trend'] > 0 ? 'text-success' : 'text-danger' }} fw-semibold">
                                <i class="ti ti-arrow-{{ $stripeData['metrics']['ltv_trend'] > 0 ? 'up' : 'down' }}-right"></i>
                                {{ abs($stripeData['metrics']['ltv_trend']) }}%
                            </small>
                        @else
                            <small class="text-muted fw-semibold">Sin datos previos</small>
                        @endif
                    </div>
                </div>
            </div>
        </div>
        @endif

        <div class="card mb-4">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
                <h5 class="card-title mb-0">
                    <i class="ti ti-history ti-xs me-1"></i>{{ __('Activity') }}
                </h5>
                <button type="button" class="btn btn-sm btn-label-primary"
                    onclick="(function(){var el=document.getElementById('activity-tab');if(el&&window.bootstrap){bootstrap.Tab.getOrCreateInstance(el).show();}})()">{{ __('Log interaction') }}</button>
            </div>
            <div class="card-body">
                @include('contact.partials.activity-history', ['interactionLimit' => 30, 'summaryOnly' => true])
            </div>
        </div>

        @php
            $certificates = $data->certificates();
        @endphp
        @if ($certificates->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="ti ti-certificate ti-xs me-1"></i>{{ __('Certificados') }}
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted mb-3">
                    {{ __('El asistente los descarga en') }}
                    <a href="{{ config('app.oba_certificate_url') }}" target="_blank" rel="noopener noreferrer">{{ config('app.oba_certificate_url') }}</a>
                    {{ __('con su email.') }}
                </p>
                <ul class="list-unstyled mb-0">
                    @foreach ($certificates as $certificate)
                    <li class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom">
                        <span>{{ $certificate->survey->title }}</span>
                        <a href="{{ route('survey.certificate.admin', [$certificate->survey, $certificate]) }}">{{ __('Descargar') }}</a>
                    </li>
                    @endforeach
                </ul>
            </div>
        </div>
        @endif

        <!-- Astral Profile -->
        @if($astralProfile)
        <div class="row g-4">
            <div class="col-12">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0">
                            <i class="ti ti-stars me-2"></i>
                            Perfil Astrológico
                        </h5>
                        <span class="badge bg-label-primary">
                            {{ $astralProfile['zodiac']['symbol'] }} {{ $astralProfile['zodiac']['sign'] }}
                        </span>
                    </div>
                    <div class="card-body">
                        <!-- Zodiac & North Node Info -->
                        <div class="row mb-3 pb-3 border-bottom">
                            <div class="col-md-6">
                                <small class="text-muted d-block">Signo Solar</small>
                                <strong>{{ $astralProfile['zodiac']['sign'] }}</strong>
                                <span class="badge bg-label-{{ $astralProfile['zodiac']['element'] === 'Fuego' ? 'danger' : ($astralProfile['zodiac']['element'] === 'Tierra' ? 'success' : ($astralProfile['zodiac']['element'] === 'Aire' ? 'info' : 'primary')) }} ms-2">
                                    {{ $astralProfile['zodiac']['element'] }}
                                </span>
                            </div>
                            <div class="col-md-6">
                                <small class="text-muted d-block">Nodo Norte</small>
                                <strong>{{ $astralProfile['north_node']['north'] }}</strong>
                            </div>
                        </div>

                        <!-- Human Design Types Details -->
                        @if(isset($astralProfile['human_design']))
                        <div class="mb-3 pb-3 border-bottom">
                            <small class="text-muted d-block mb-2">
                                <i class="ti ti-{{ isset($astralProfile['is_complete']) && $astralProfile['is_complete'] ? 'circle-check' : 'alert-circle' }} ti-xs me-1"></i>
                                {{ isset($astralProfile['is_complete']) && $astralProfile['is_complete'] ? 'Diseño Humano' : 'Tipos probables de Diseño Humano (estimación)' }}:
                            </small>
                            @foreach($astralProfile['human_design']['top_types'] as $type)
                                <div class="mb-2">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <strong class="text-sm">{{ $type['type'] }}</strong>
                                        <span class="badge bg-label-primary">{{ $type['probability'] }}%</span>
                                    </div>
                                    <p class="text-muted mb-0" style="font-size: 0.875rem;">
                                        {{ $type['description'] }}
                                    </p>
                                </div>
                            @endforeach
                            @if(!isset($astralProfile['is_complete']) || !$astralProfile['is_complete'])
                                @php
                                    $missingData = [];
                                    if (empty($astralProfile['has_time'])) $missingData[] = 'hora de nacimiento';
                                    if (empty($astralProfile['has_location'])) $missingData[] = 'lugar de nacimiento';
                                    $missingText = !empty($missingData) ? 'Falta: ' . implode(' y ', $missingData) : 'Datos incompletos';
                                @endphp
                                <div class="alert alert-warning mt-2 mb-0 py-2 px-3" role="alert" style="font-size: 0.8rem;">
                                    <i class="ti ti-alert-triangle me-1"></i>
                                    <strong>Estimación:</strong> {{ $missingText }}. Para cálculo exacto del ascendente y diseño humano
                                    <a href="javascript:;" class="alert-link" data-bs-toggle="modal" data-bs-target="#astralDataModal">completa los datos aquí</a>.
                                </div>
                            @endif
                        </div>
                        @endif

                        <!-- AI Interpretation -->
                        <div class="mb-3">
                            <p class="mb-0" style="line-height: 1.6; text-align: justify;">
                                {{ $astralProfile['interpretation'] }}
                            </p>
                        </div>

                        <!-- Metadata -->
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top">
                            <small class="text-muted">
                                <a href="javascript:;" data-bs-toggle="modal" data-bs-target="#astralDataModal" class="text-muted text-decoration-none" title="{{ isset($astralProfile['is_complete']) && $astralProfile['is_complete'] ? 'Editar datos de nacimiento' : 'Completar datos de nacimiento' }}">
                                    <i class="ti ti-calendar ti-xs me-1"></i>
                                    {{ $astralProfile['birth_date'] }} ({{ $astralProfile['age'] }} años)
                                </a>
                            </small>
                            <small class="text-muted">
                                <i class="ti ti-sparkles ti-xs me-1"></i>
                                Generado con AI
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>

    <!-- Notes -->
    <div class="col-lg-4">
        @can('update', $data)
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">Asistente de visión</h5>
            </div>
            <div class="card-body">
                <p class="text-muted small">El prompt o el embudo de entrada se usan cuando esta persona habla en la sala de visión, igual que el asistente del chat.</p>
                <form method="post" action="{{ route('contact.vision-assistant', $data->id) }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="contact_vision_prompt_key">Prompt de entrada</label>
                        <select name="prompt_key" id="contact_vision_prompt_key" class="form-select select2">
                            <option value="">Usar el del equipo</option>
                            @foreach($visionAssistantPromptOptions ?? [] as $option)
                                <option value="{{ $option['key'] }}" @selected($data->visionAssistantPromptKey() === $option['key'])>
                                    {{ $option['label'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="contact_vision_funnel_id">Embudo</label>
                        <select name="funnel_id" id="contact_vision_funnel_id" class="form-select select2">
                            <option value="">Usar el del equipo</option>
                            @foreach($visionAssistantFunnelOptions ?? [] as $funnel)
                                <option value="{{ $funnel['id'] }}" @selected((int) $data->visionFunnelId() === (int) $funnel['id'])>
                                    {{ $funnel['name'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">Guardar asistente</button>
                </form>
            </div>
        </div>
        @endcan
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">Notas</h5>
                <button class="btn btn-warning btn-xs" onclick="toggleNotesEdit()">
                    <i class="ti ti-device-floppy me-1"></i>Guardar
                </button>
            </div>
            <div class="card-body">
                <textarea id="contact-notes" class="form-control" rows="10" placeholder="Escribe tus notas aquí...">{{ $data->data->notes ?? '' }}</textarea>
            </div>
        </div>
    </div>
</div>
@endif
