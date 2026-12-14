@extends('layouts/contentNavbarLayout')

@section('title', 'Editar dominio')

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">
            <span class="text-muted fw-light">Hosting/</span> {{ $domain->domain }}
        </h4>
        <p class="text-muted mb-0">Editar datos del dominio</p>
    </div>
    <div class="d-flex align-content-center flex-wrap gap-2 mt-3 mt-md-0">
        <a href="{{ route('domain.show', $domain->id) }}" class="btn btn-label-secondary waves-effect waves-light">
            <i class="ti ti-arrow-left me-1"></i> Volver
        </a>
    </div>
</div>

<div class="card mb-4">
    <h5 class="card-header">Dominio</h5>
    <form class="card-body" method="POST" action="{{ route('domain.update', $domain->id) }}">
        @csrf
        @method('PUT')

        <div class="row g-3">
            <div class="col-md-4">
                <x-client-select
                    id="enterprise_id"
                    label="Empresa"
                    :selected="$association['enterpriseId']"
                    :allowNull="true"
                />
            </div>
            <div class="col-md-4">
                <label for="service_id" class="form-label">Servicio</label>
                <select class="select2 form-select @error('service_id') is-invalid @enderror" id="service_id" name="service_id">
                    <option value="">Sin servicio vinculado</option>
                    @foreach ($association['services'] as $service)
                        @continue((string) $service['enterprise_id'] !== (string) $association['enterpriseId'])
                        <option value="{{ $service['id'] }}" @selected((string) $association['serviceId'] === (string) $service['id']) @if ($service['linked'] !== []) data-linked="{{ implode(', ', $service['linked']) }}" @endif>
                            {{ $service['label'] }}
                        </option>
                    @endforeach
                </select>
                @error('service_id')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>
            <div class="col-md-4">
                <label for="subscription_id" class="form-label">Suscripción</label>
                <select class="select2 form-select @error('subscription_id') is-invalid @enderror" id="subscription_id" name="subscription_id">
                    <option value="">Sin suscripción vinculada</option>
                    @foreach ($association['subscriptions'] as $subscription)
                        @php
                            $code = (string) ($association['enterpriseCodes'][$association['enterpriseId']] ?? '');
                            $matchesCompany = $code !== '' && $subscription['customer_id'] === $code;
                            $matchesService = in_array((int) $association['enterpriseId'], $subscription['enterprise_ids'], true);
                            $isCurrent = (string) $association['subscriptionId'] === (string) $subscription['id'];
                        @endphp
                        @continue(! $matchesCompany && ! $matchesService && ! $isCurrent)
                        <option value="{{ $subscription['id'] }}" @selected($isCurrent)>{{ $subscription['label'] }}</option>
                    @endforeach
                </select>
                @error('subscription_id')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
                <div class="form-text">La suscripción queda en el servicio elegido.</div>
            </div>

            <div class="col-md-6">
                <label for="domain" class="form-label">Nombre del dominio (*)</label>
                <input type="text" class="form-control @error('domain') is-invalid @enderror" id="domain" name="domain" value="{{ old('domain', $domain->domain) }}" required placeholder="ejemplo.com">
                @error('domain')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-6">
                <label for="server_id" class="form-label">Servidor (*)</label>
                <select class="form-select @error('server_id') is-invalid @enderror" id="server_id" name="server_id" required>
                    <option value="">Seleccionar servidor</option>
                    @foreach ($servers as $server)
                        <option value="{{ $server->id }}" {{ old('server_id', $domain->server_id) == $server->id ? 'selected' : '' }}>
                            {{ $server->name }}
                        </option>
                    @endforeach
                </select>
                @error('server_id')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-6">
                <label for="username" class="form-label">Usuario (*)</label>
                <input type="text" class="form-control @error('username') is-invalid @enderror" id="username" name="username" value="{{ old('username', $domain->username) }}" required placeholder="Usuario cPanel">
                @error('username')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-6">
                <label for="plan" class="form-label">Plan</label>
                <input type="text" class="form-control @error('plan') is-invalid @enderror" id="plan" name="plan" value="{{ old('plan', $domain->plan) }}" placeholder="Plan de hosting">
                @error('plan')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-6">
                <label for="site_type" class="form-label">Tipo de sitio</label>
                <select class="form-select @error('site_type') is-invalid @enderror" id="site_type" name="site_type">
                    <option value="">Seleccionar tipo</option>
                    <option value="WordPress" {{ old('site_type', $domain->site_type) == 'WordPress' ? 'selected' : '' }}>WordPress</option>
                    <option value="Laravel" {{ old('site_type', $domain->site_type) == 'Laravel' ? 'selected' : '' }}>Laravel</option>
                    <option value="Static" {{ old('site_type', $domain->site_type) == 'Static' ? 'selected' : '' }}>HTML estático</option>
                    <option value="Other" {{ old('site_type', $domain->site_type) == 'Other' ? 'selected' : '' }}>Otro</option>
                </select>
                @error('site_type')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-6">
                <label for="php_version" class="form-label">Versión PHP</label>
                <select class="form-select @error('php_version') is-invalid @enderror" id="php_version" name="php_version">
                    <option value="">Seleccionar versión</option>
                    <option value="8.2" {{ old('php_version', $domain->php_version) == '8.2' ? 'selected' : '' }}>PHP 8.2</option>
                    <option value="8.1" {{ old('php_version', $domain->php_version) == '8.1' ? 'selected' : '' }}>PHP 8.1</option>
                    <option value="8.0" {{ old('php_version', $domain->php_version) == '8.0' ? 'selected' : '' }}>PHP 8.0</option>
                    <option value="7.4" {{ old('php_version', $domain->php_version) == '7.4' ? 'selected' : '' }}>PHP 7.4</option>
                    <option value="7.3" {{ old('php_version', $domain->php_version) == '7.3' ? 'selected' : '' }}>PHP 7.3</option>
                </select>
                @error('php_version')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-12">
                <label for="notes" class="form-label">Notas</label>
                <textarea class="form-control @error('notes') is-invalid @enderror" id="notes" name="notes" rows="3" placeholder="Notas adicionales sobre este dominio">{{ old('notes', $domain->notes) }}</textarea>
                @error('notes')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-md-4">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="suspended" name="suspended" {{ old('suspended', $domain->suspended) ? 'checked' : '' }}>
                    <label class="form-check-label" for="suspended">Suspender</label>
                </div>
            </div>
            <div class="col-md-4">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="needs_update" name="needs_update" {{ old('needs_update', $domain->needs_update) ? 'checked' : '' }}>
                    <label class="form-check-label" for="needs_update">Requiere actualización</label>
                </div>
            </div>
            <div class="col-md-4">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="is_working" name="is_working" {{ old('is_working', $domain->is_working) ? 'checked' : '' }}>
                    <label class="form-check-label" for="is_working">Funcionando</label>
                </div>
            </div>
        </div>

        <div class="pt-4">
            <div class="col-12 d-flex gap-2">
                <button type="submit" class="btn btn-primary waves-effect waves-light">Guardar</button>
                <button type="reset" class="btn btn-label-secondary waves-effect" onclick="location.href='{{ route('domain.show', $domain->id) }}'">Cancelar</button>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const serviceChoices = @json($association['services']);
    const subscriptionChoices = @json($association['subscriptions']);
    const enterpriseCodes = @json($association['enterpriseCodes']);
    let preferredServiceId = @json((string) $association['serviceId']);
    let preferredSubscriptionId = @json((string) $association['subscriptionId']);
    let lastEnterpriseId = String(jQuery('#enterprise_id').val() || '');
    const serviceSelect = document.getElementById('service_id');
    const subscriptionSelect = document.getElementById('subscription_id');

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

    function rebuild(select, html, placeholder) {
        if (! select || ! window.jQuery || ! jQuery.fn.select2) {
            return;
        }

        const $select = jQuery(select);
        if ($select.hasClass('select2-hidden-accessible')) {
            $select.select2('destroy');
        }

        select.innerHTML = html;
        $select.select2({
            width: '100%',
            placeholder: placeholder,
            allowClear: true,
            dropdownParent: jQuery(document.body),
            templateResult: select === serviceSelect ? function (data) {
                return formatServiceOption(data, false);
            } : undefined,
            templateSelection: select === serviceSelect ? function (data) {
                return formatServiceOption(data, true);
            } : function (data) {
                return data.text;
            }
        });
    }

    function renderServices() {
        const enterpriseId = String(jQuery('#enterprise_id').val() || '');
        const current = String(preferredServiceId || '');
        let html = '<option value="">Sin servicio vinculado</option>';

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

        rebuild(serviceSelect, html, enterpriseId === '' ? 'Elige una empresa primero' : 'Sin servicio vinculado');
    }

    function subscriptionMatches(subscription, enterpriseId) {
        if (String(subscription.id) === String(preferredSubscriptionId || '')) {
            return true;
        }

        const code = String(enterpriseCodes[enterpriseId] || '');
        if (code !== '' && String(subscription.customer_id || '') === code) {
            return true;
        }

        return (subscription.enterprise_ids || []).map(String).indexOf(String(enterpriseId)) !== -1;
    }

    function renderSubscriptions() {
        const enterpriseId = String(jQuery('#enterprise_id').val() || '');
        const current = String(preferredSubscriptionId || '');
        let html = '<option value="">Sin suscripción vinculada</option>';

        subscriptionChoices.forEach(function (subscription) {
            if (enterpriseId === '' || ! subscriptionMatches(subscription, enterpriseId)) {
                return;
            }

            const selected = String(subscription.id) === current ? ' selected' : '';
            html += '<option value="' + subscription.id + '"' + selected + '>'
                + escapeHtml(subscription.label)
                + '</option>';
        });

        rebuild(subscriptionSelect, html, 'Sin suscripción vinculada');
    }

    jQuery('#enterprise_id').on('change', function () {
        const next = String(jQuery(this).val() || '');
        if (next === lastEnterpriseId) {
            return;
        }

        lastEnterpriseId = next;
        preferredServiceId = '';
        preferredSubscriptionId = '';
        renderServices();
        renderSubscriptions();
    });

    jQuery(serviceSelect).on('change', function () {
        const next = String(jQuery(this).val() || '');
        if (next === String(preferredServiceId || '')) {
            return;
        }

        preferredServiceId = next;
        const chosen = serviceChoices.find(function (service) {
            return String(service.id) === preferredServiceId;
        });
        preferredSubscriptionId = chosen && chosen.subscription_id ? String(chosen.subscription_id) : '';
        renderSubscriptions();
    });

    renderServices();
    renderSubscriptions();
})();
</script>
@endpush
