@extends('layouts/layoutMaster')

@section('title', isset($hosting) ? 'Editar Hosting' : 'Agregar Nuevo Hosting')

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">
            <span class="text-muted fw-light">Hosting/</span>
            {{ isset($hosting) ? 'Editar' : 'Agregar Nuevo Hosting' }}
        </h4>
        <p class="text-muted">Provisiona y administra cuentas de hosting para tus clientes.</p>
    </div>
    <div class="mt-3 mt-md-0">
        <a href="{{ route('hosting.index') }}" class="btn btn-label-secondary waves-effect waves-light">
            <i class="ti ti-arrow-left me-1"></i>
            Volver
        </a>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title">Detalles del Hosting</h5>
            </div>
            <div class="card-body">
                @if(isset($hosting))
                    <form method="POST" action="{{ route('hosting.update', $hosting->id) }}" novalidate>
                    @method('PUT')
                @else
                    <form method="POST" action="{{ route('hosting.store') }}" id="hosting-form" novalidate>
                @endif
                    @csrf

                    @error('provision')
                        <div class="alert alert-danger">
                            <strong>No se pudo crear la cuenta en cPanel</strong>
                            <div class="mb-0 mt-1" style="white-space: pre-wrap;">{{ $message }}</div>
                        </div>
                    @enderror

                    @php
                        $currentHostingId = isset($hosting) ? (int) $hosting->id : 0;
                        $serviceChoices = collect($services ?? [])->map(function ($service) use ($currentHostingId) {
                            $linked = $service->relationLoaded('domains') ? $service->domains : collect();
                            $status = $service->statusBadge();

                            return [
                                'id' => (int) $service->id,
                                'enterprise_id' => (int) $service->enterprise_id,
                                'label' => (string) ($service->description ?: ($service->category?->name ?? 'Servicio')),
                                'category' => (string) ($service->category?->name ?? ''),
                                'status_label' => $status['label'],
                                'status_class' => $status['class'],
                                'linked' => $linked
                                    ->filter(fn ($domain) => (int) $domain->id !== $currentHostingId)
                                    ->pluck('domain')
                                    ->filter()
                                    ->values()
                                    ->all(),
                            ];
                        })->values();
                        $selectedEnterpriseId = old('enterprise_id', isset($hosting)
                            ? ($hosting->service?->enterprise_id ?? '')
                            : ($enterpriseId ?? ''));
                        $selectedServiceId = old('service_id', isset($hosting)
                            ? ($hosting->service_id ?? '')
                            : ($serviceId ?? ''));
                        $emptyServiceLabel = isset($hosting) ? 'Sin servicio vinculado' : 'Crear servicio nuevo al guardar';
                    @endphp
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <x-client-select
                                id="enterprise_id"
                                label="Empresa"
                                :selected="$selectedEnterpriseId"
                                :allowNull="true"
                            />
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex align-items-center mb-2" style="height: 1.375rem;">
                                <label for="service_id" class="form-label mb-0">Servicio</label>
                            </div>
                            <select class="select2 form-select @error('service_id') is-invalid @enderror" id="service_id" name="service_id">
                                <option value="">{{ $emptyServiceLabel }}</option>
                                @if ($selectedServiceId)
                                    @php
                                        $selectedService = collect($services ?? [])->firstWhere('id', (int) $selectedServiceId);
                                    @endphp
                                    @if ($selectedService)
                                        <option value="{{ $selectedService->id }}" selected>
                                            {{ $selectedService->description ?: ($selectedService->category?->name ?? 'Servicio') }}
                                        </option>
                                    @endif
                                @endif
                            </select>
                            @error('service_id')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                            <div class="form-text">
                                Elige la empresa y después el servicio. Los que ya tienen hosting aparecen marcados.
                                @if (! isset($hosting))
                                    Si eliges empresa sin servicio, se creará uno al guardar.
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <x-input-general
                                id="domain"
                                label="Nombre de Dominio (*)"
                                value="{{ old('domain', $hosting->domain ?? '') }}"
                            />
                        </div>
                        <div class="col-md-6">
                            <label for="server_id" class="form-label">Servidor (*)</label>
                            <select class="select2 form-select @error('server_id') is-invalid @enderror" id="server_id" name="server_id">
                                @if($servers->count() !== 1)
                                    <option value="" disabled @selected(! old('server_id', isset($hosting) ? $hosting->server_id : ''))>Seleccionar servidor</option>
                                @endif
                                @foreach ($servers as $server)
                                    @php
                                        $selectedServerId = old('server_id', isset($hosting) ? $hosting->server_id : ($servers->count() === 1 ? $server->id : ''));
                                    @endphp
                                    <option value="{{ $server->id }}" 
                                        {{ (string) $selectedServerId === (string) $server->id ? 'selected' : '' }}>
                                        {{ $server->name }} ({{ $server->server_url }})
                                    </option>
                                @endforeach
                            </select>
                            @error('server_id')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <x-input-general
                                id="username"
                                label="Nombre de Usuario (*)"
                                value="{{ old('username', $hosting->username ?? '') }}"
                                maxlength="16"
                            />
                        </div>
                        
                        @include('hosting.partials.plan-select', [
                            'selectedPlan' => old('plan', isset($hosting) ? $hosting->plan : ''),
                            'selectedServerId' => old('server_id', isset($hosting) ? $hosting->server_id : ''),
                            'required' => true,
                        ])
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="site_type" class="form-label">Tipo de Sitio</label>
                            <select class="select2 form-select @error('site_type') is-invalid @enderror" id="site_type" name="site_type">
                                <option value="">Seleccionar Tipo</option>
                                <option value="WordPress" {{ old('site_type', $hosting->site_type ?? '') == 'WordPress' ? 'selected' : '' }}>WordPress</option>
                                <option value="Laravel" {{ old('site_type', $hosting->site_type ?? '') == 'Laravel' ? 'selected' : '' }}>Laravel</option>
                                <option value="Static" {{ old('site_type', $hosting->site_type ?? '') == 'Static' ? 'selected' : '' }}>HTML Estático</option>
                                <option value="Other" {{ old('site_type', $hosting->site_type ?? '') == 'Other' ? 'selected' : '' }}>Otro</option>
                            </select>
                            @error('site_type')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        
                        <div class="col-md-6">
                            <label for="php_version" class="form-label">Versión PHP</label>
                            <select class="select2 form-select @error('php_version') is-invalid @enderror" id="php_version" name="php_version">
                                <option value="">Seleccionar Versión</option>
                                <option value="8.2" {{ old('php_version', $hosting->php_version ?? '') == '8.2' ? 'selected' : '' }}>PHP 8.2</option>
                                <option value="8.1" {{ old('php_version', $hosting->php_version ?? '') == '8.1' ? 'selected' : '' }}>PHP 8.1</option>
                                <option value="8.0" {{ old('php_version', $hosting->php_version ?? '') == '8.0' ? 'selected' : '' }}>PHP 8.0</option>
                                <option value="7.4" {{ old('php_version', $hosting->php_version ?? '') == '7.4' ? 'selected' : '' }}>PHP 7.4</option>
                                <option value="7.3" {{ old('php_version', $hosting->php_version ?? '') == '7.3' ? 'selected' : '' }}>PHP 7.3</option>
                            </select>
                            @error('php_version')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-12">
                            <label for="notes" class="form-label">Notas</label>
                            <textarea class="form-control @error('notes') is-invalid @enderror" 
                                id="notes" name="notes" rows="3" 
                                placeholder="Notas adicionales sobre este hosting">{{ old('notes', $hosting->notes ?? '') }}</textarea>
                            @error('notes')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    
                    @if(isset($hosting))
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="needs_update" name="needs_update"
                                    {{ old('needs_update', $hosting->needs_update ?? false) ? 'checked' : '' }}>
                                <label class="form-check-label" for="needs_update">Necesita actualización</label>
                            </div>
                            <div class="form-text">Marca sitios pendientes de actualizar CMS, plugins o dependencias.</div>
                        </div>
                    </div>
                    @else
                    <div class="alert alert-info mb-3">
                        La contraseña cPanel se generará automáticamente y se mostrará una sola vez al crear la cuenta.
                        @if(! empty($hostingContactEmail))
                            <span class="d-block mt-1">Email de contacto en cPanel: <strong>{{ $hostingContactEmail }}</strong></span>
                        @endif
                    </div>
                    @endif
                    
                    <div class="row">
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary">
                                {{ isset($hosting) ? 'Actualizar Hosting' : 'Crear Hosting' }}
                            </button>
                            <a href="{{ route('hosting.index') }}" class="btn btn-outline-secondary">Cancelar</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@section('page-script')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const serverSelect = document.getElementById('server_id');
    const planSelect = document.getElementById('plan');
    const planHelp = document.getElementById('plan-help');
    const domainInput = document.getElementById('domain');
    const usernameInput = document.getElementById('username');
    const selectedPlan = @json(old('plan', isset($hosting) ? $hosting->plan : ''));
    const plansUrlTemplate = @json(route('server.plans', ['server' => '__SERVER__']));
    let usernameManuallyEdited = @json((bool) old('username'));

    function suggestUsername(domain) {
        domain = (domain || '').trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0];
        let label = domain.split('.')[0] || domain;
        let username = label.replace(/[-.]/g, '').replace(/[^a-z0-9_]/g, '');

        if (! username || ! /^[a-z]/.test(username)) {
            username = 'u' + label.replace(/[^a-z0-9_]/g, '');
        }

        username = username.slice(0, 16);

        return username || 'site';
    }

    function applySuggestedUsername() {
        if (! usernameManuallyEdited && usernameInput && domainInput && domainInput.value) {
            usernameInput.value = suggestUsername(domainInput.value);
        }
    }

    if (domainInput) {
        domainInput.addEventListener('input', applySuggestedUsername);
        domainInput.addEventListener('blur', function () {
            this.value = this.value.trim().toLowerCase();
            applySuggestedUsername();
        });
    }

    if (usernameInput) {
        usernameInput.addEventListener('input', function () {
            usernameManuallyEdited = true;
        });
    }

    applySuggestedUsername();

    const serviceChoices = @json($serviceChoices);
    const emptyServiceLabel = @json($emptyServiceLabel);
    let preferredServiceId = @json((string) $selectedServiceId);
    let lastEnterpriseId = String(jQuery('#enterprise_id').val() || '');
    const serviceSelect = document.getElementById('service_id');

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatServiceOption(data, compact) {
        if (! data.id || ! data.element) {
            return data.text;
        }

        const row = document.createElement('span');
        row.className = 'd-flex align-items-center justify-content-between gap-2';

        const text = document.createElement('span');
        text.className = 'd-block min-w-0';

        const name = document.createElement('span');
        name.className = 'd-block text-truncate';
        name.textContent = data.text;
        text.appendChild(name);

        const category = data.element.getAttribute('data-category') || '';
        if (! compact && category && category !== data.text) {
            const subtitle = document.createElement('small');
            subtitle.className = 'd-block text-muted text-truncate';
            subtitle.textContent = category;
            text.appendChild(subtitle);
        }

        row.appendChild(text);

        const meta = document.createElement('span');
        meta.className = 'd-inline-flex align-items-center gap-2 flex-shrink-0';

        const status = data.element.getAttribute('data-status') || '';
        const statusClasses = {
            'bg-label-secondary': true,
            'bg-label-success': true,
            'bg-label-warning': true,
            'bg-label-danger': true,
            'bg-label-info': true
        };
        const statusClass = statusClasses[data.element.getAttribute('data-status-class')]
            ? data.element.getAttribute('data-status-class')
            : 'bg-label-secondary';

        if (status) {
            const badge = document.createElement('span');
            badge.className = 'badge rounded-pill ' + statusClass;
            badge.textContent = status;
            meta.appendChild(badge);
        }

        const linked = data.element.getAttribute('data-linked') || '';
        if (linked) {
            const mark = document.createElement('i');
            mark.className = 'ti ti-check text-warning';
            mark.title = 'Ya asociado a ' + linked;
            mark.setAttribute('aria-label', 'Ya asociado a ' + linked);
            meta.appendChild(mark);
        }

        if (meta.childNodes.length) {
            row.appendChild(meta);
        }

        return row;
    }

    function renderServices() {
        if (! serviceSelect || ! window.jQuery || ! jQuery.fn.select2) {
            return;
        }

        const $service = jQuery(serviceSelect);
        const enterpriseId = String(jQuery('#enterprise_id').val() || '');
        const current = String(preferredServiceId || '');
        let html = '<option value="">' + escapeHtml(emptyServiceLabel) + '</option>';

        serviceChoices.forEach(function (service) {
            if (enterpriseId === '' || String(service.enterprise_id) !== enterpriseId) {
                return;
            }

            const linked = (service.linked || []).join(', ');
            const selected = String(service.id) === current ? ' selected' : '';
            html += '<option value="' + service.id + '"'
                + (linked ? ' data-linked="' + escapeHtml(linked) + '"' : '')
                + ' data-category="' + escapeHtml(service.category || '') + '"'
                + ' data-status="' + escapeHtml(service.status_label || '') + '"'
                + ' data-status-class="' + escapeHtml(service.status_class || '') + '"'
                + selected + '>'
                + escapeHtml(service.label)
                + '</option>';
        });

        if ($service.hasClass('select2-hidden-accessible')) {
            $service.select2('destroy');
        }

        serviceSelect.innerHTML = html;

        $service.select2({
            width: '100%',
            placeholder: enterpriseId === '' ? 'Elige una empresa primero' : emptyServiceLabel,
            allowClear: true,
            dropdownParent: jQuery(document.body),
            templateResult: function (data) {
                return formatServiceOption(data, false);
            },
            templateSelection: function (data) {
                return formatServiceOption(data, true);
            }
        });
    }

    jQuery('#enterprise_id').on('change', function () {
        const next = String(jQuery(this).val() || '');
        if (next === lastEnterpriseId) {
            return;
        }

        lastEnterpriseId = next;
        preferredServiceId = '';
        renderServices();
    });
    renderServices();

    if (! serverSelect || ! planSelect) {
        return;
    }

    function styleSelect(select) {
        if (! select || ! window.jQuery || ! jQuery.fn.select2) {
            return;
        }

        const $select = jQuery(select);
        if ($select.hasClass('select2-hidden-accessible')) {
            $select.select2('destroy');
        }

        $select.select2({
            width: '100%',
            minimumResultsForSearch: 8,
            dropdownParent: jQuery(document.body),
        });
    }

    ['server_id', 'site_type', 'php_version'].forEach(function (id) {
        styleSelect(document.getElementById(id));
    });

    function setPlanHelp(message, show) {
        if (! planHelp) {
            return;
        }

        planHelp.textContent = message;
        planHelp.classList.toggle('d-none', ! show);
    }

    function renderPlanOptions(plans, currentPlan) {
        let html = '<option value="">Seleccionar plan</option>';

        plans.forEach(function (planName) {
            const selected = currentPlan === planName ? ' selected' : '';
            html += '<option value="' + planName + '"' + selected + '>' + planName + '</option>';
        });

        if (currentPlan && ! plans.includes(currentPlan)) {
            html += '<option value="' + currentPlan + '" selected>' + currentPlan + ' (actual)</option>';
        }

        planSelect.innerHTML = html;
        planSelect.disabled = false;
        styleSelect(planSelect);
    }

    function loadPlans(serverId, currentPlan) {
        if (! serverId) {
            planSelect.innerHTML = '<option value="">Seleccionar servidor primero</option>';
            planSelect.disabled = true;
            styleSelect(planSelect);
            setPlanHelp('', false);

            return;
        }

        planSelect.disabled = true;
        planSelect.innerHTML = '<option value="">Cargando planes...</option>';
        styleSelect(planSelect);
        setPlanHelp('', false);

        const url = plansUrlTemplate.replace('__SERVER__', serverId);

        fetch(url, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { ok: response.ok, data: data };
                });
            })
            .then(function ({ ok, data }) {
                if (! ok || ! data.success) {
                    planSelect.innerHTML = '<option value="">' + (data.message || 'No se pudieron cargar los planes') + '</option>';
                    planSelect.disabled = true;
                    styleSelect(planSelect);

                    return;
                }

                renderPlanOptions(data.plans || [], currentPlan);

                if (data.limited_to_account) {
                    setPlanHelp('Solo se pudo obtener el plan actual de la cuenta. Si es reseller, verifique que el usuario tenga acceso WHM.', true);
                }
            })
            .catch(function () {
                planSelect.innerHTML = '<option value="">Error al cargar planes</option>';
                planSelect.disabled = true;
                styleSelect(planSelect);
            });
    }

    serverSelect.addEventListener('change', function () {
        loadPlans(this.value, '');
    });

    if (serverSelect.value) {
        loadPlans(serverSelect.value, selectedPlan);
    }

    const hostingForm = document.getElementById('hosting-form') || document.querySelector('form');

    if (hostingForm) {
        hostingForm.addEventListener('submit', function () {
            planSelect.disabled = false;
        });
    }
});
</script>
@endsection 