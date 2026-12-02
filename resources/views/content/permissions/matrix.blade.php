@extends('layouts/layoutMaster')

@section('title', __('Permissions'))

@section('page-style')
<style>
  .perm-matrix-wrap {
    overflow: auto;
    max-height: calc(100vh - 220px);
    border: 1px solid var(--bs-border-color);
    border-radius: .375rem;
    background: var(--bs-body-bg);
  }
  .perm-matrix {
    border-collapse: separate;
    border-spacing: 0;
    width: max-content;
    min-width: 100%;
    font-size: .8125rem;
  }
  .perm-matrix th,
  .perm-matrix td {
    border-right: 1px solid var(--bs-border-color);
    border-bottom: 1px solid var(--bs-border-color);
    padding: .35rem .5rem;
    white-space: nowrap;
    vertical-align: middle;
  }
  .perm-matrix thead th {
    position: sticky;
    top: 0;
    z-index: 3;
    background: var(--bs-gray-100);
    font-weight: 600;
  }
  .perm-matrix .sticky-col {
    position: sticky;
    left: 0;
    z-index: 2;
    background: var(--bs-body-bg);
    min-width: 220px;
    max-width: 260px;
    box-shadow: 2px 0 0 var(--bs-border-color);
  }
  .perm-matrix thead .sticky-col {
    z-index: 4;
    background: var(--bs-gray-100);
  }
  .perm-matrix .sticky-meta {
    position: sticky;
    left: 220px;
    z-index: 2;
    background: var(--bs-body-bg);
    min-width: 160px;
    box-shadow: 2px 0 0 var(--bs-border-color);
  }
  .perm-matrix thead .sticky-meta {
    z-index: 4;
    background: var(--bs-gray-100);
  }
  .perm-cell-yes {
    background: rgba(40, 199, 111, .18);
    color: #28c76f;
    text-align: center;
    font-weight: 600;
  }
  .perm-cell-no {
    background: rgba(234, 84, 85, .12);
    color: #ea5455;
    text-align: center;
    font-weight: 600;
  }
  .perm-col-head {
    writing-mode: horizontal-tb;
    max-width: 140px;
    white-space: normal;
    line-height: 1.2;
    font-size: .75rem;
  }
  .perm-group-chip {
    font-size: .65rem;
    letter-spacing: .02em;
  }
</style>
@endsection

@section('content')
@php
  $mode = in_array($viewMode, ['policies', 'tools_staff', 'tools_whatsapp', 'tools_catalog', 'legend'], true)
    ? $viewMode
    : 'policies';
  $users = $matrix['users'];
  $policyColumns = $matrix['policy_columns'];
  $toolColumns = $matrix['tool_columns'];
@endphp

<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
  <div class="d-flex flex-column justify-content-center">
    <h4 class="mb-1 mt-3">{{ __('Permissions') }}</h4>
    <p class="text-muted mb-0">
      {{ __('Matriz en vivo del equipo') }}
      <strong>{{ $matrix['team']['name'] }}</strong>
      — {{ __('roles, policies, tools (backend + API)') }}
    </p>
  </div>
  <div class="d-flex align-content-center flex-wrap gap-2 mt-3 mt-md-0">
    @if ($mode !== 'legend')
      <a href="{{ route('permissions.export', ['view' => $mode]) }}" class="btn btn-label-secondary">
        <i class="ti ti-file-spreadsheet me-1"></i>{{ __('Export CSV') }}
      </a>
    @endif
    <a href="{{ route('permissions.json') }}" class="btn btn-label-primary" target="_blank" rel="noopener">
      <i class="ti ti-code me-1"></i>JSON
    </a>
  </div>
</div>

<div class="mb-3 d-flex flex-wrap gap-2">
  <a href="{{ route('permissions.index', ['view' => 'policies']) }}"
     class="btn btn-sm {{ $mode === 'policies' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Políticas / Gates') }}
  </a>
  <a href="{{ route('permissions.index', ['view' => 'tools_staff']) }}"
     class="btn btn-sm {{ $mode === 'tools_staff' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · Backend + API') }}
  </a>
  <a href="{{ route('permissions.index', ['view' => 'tools_whatsapp']) }}"
     class="btn btn-sm {{ $mode === 'tools_whatsapp' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · WhatsApp cliente') }}
  </a>
  <a href="{{ route('permissions.index', ['view' => 'tools_catalog']) }}"
     class="btn btn-sm {{ $mode === 'tools_catalog' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · Catálogo') }}
  </a>
  <a href="{{ route('permissions.index', ['view' => 'legend']) }}"
     class="btn btn-sm {{ $mode === 'legend' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Cómo se aplica') }}
  </a>
</div>

@if ($mode === 'legend')
  <div class="row g-3 mb-4">
    @foreach ($matrix['legend']['surfaces'] as $surface)
      <div class="col-md-6">
        <div class="card h-100">
          <div class="card-header">
            <h6 class="mb-0">{{ $surface['title'] }}</h6>
            <small class="text-muted">{{ $surface['key'] }}</small>
          </div>
          <div class="card-body">
            <p class="mb-0">{{ $surface['body'] }}</p>
          </div>
        </div>
      </div>
    @endforeach
  </div>
  <div class="row g-3">
    @foreach ($matrix['legend']['rule_types'] as $rule)
      <div class="col-md-6">
        <div class="card h-100 border">
          <div class="card-header">
            <span class="badge bg-label-primary me-1">{{ $rule['key'] }}</span>
            <strong>{{ $rule['title'] }}</strong>
          </div>
          <div class="card-body">
            <p class="mb-0">{{ $rule['body'] }}</p>
          </div>
        </div>
      </div>
    @endforeach
  </div>

  <div class="card mt-4">
    <div class="card-header">
      <h5 class="mb-0">{{ __('Regla por herramienta') }}</h5>
    </div>
    <div class="table-responsive">
      <table class="table table-sm">
        <thead>
          <tr>
            <th>{{ __('Tool') }}</th>
            <th>{{ __('Grupo') }}</th>
            <th>{{ __('Regla') }}</th>
            <th>{{ __('Backend + API') }}</th>
            <th>{{ __('WhatsApp cliente') }}</th>
            <th>{{ __('Catálogo') }}</th>
          </tr>
        </thead>
        <tbody>
          @foreach ($toolColumns as $column)
            <tr>
              <td><code>{{ $column['name'] }}</code></td>
              <td><span class="badge bg-label-secondary perm-group-chip">{{ $column['group_label'] }}</span></td>
              <td class="small">{{ $column['rule'] }}</td>
              <td class="small">{{ $column['surfaces']['staff_backend_api'] }}</td>
              <td class="small">{{ $column['surfaces']['whatsapp_customer'] }}</td>
              <td class="small">{{ $column['surfaces']['catalog_flow'] }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
@else
  <div class="card mb-2">
    <div class="card-body py-2 small text-muted">
      @if ($mode === 'policies')
        {{ __('Celdas = Gate/Policy del usuario en el equipo actual. Backend (session) y API Sanctum comparten el mismo resultado.') }}
      @elseif ($mode === 'tools_staff')
        {{ __('Celdas = AssistantToolAuthorizationService::denyReasonForTool (staff). Aplica a web assistant y /api/assistant/*.') }}
      @elseif ($mode === 'tools_whatsapp')
        {{ __('Celdas = misma service con whatsappInboundCustomer=true (allowlist de comprador).') }}
      @else
        {{ __('Celdas = exposedToolNames en routing de catálogo (schemas enviados al modelo).') }}
      @endif
      <span class="ms-2">✓ {{ __('permitido') }} · ✗ {{ __('denegado') }} · hover = motivo</span>
    </div>
  </div>

  <div class="perm-matrix-wrap">
    <table class="perm-matrix">
      <thead>
        <tr>
          <th class="sticky-col">{{ __('Usuario') }}</th>
          <th class="sticky-meta">{{ __('Roles') }}</th>
          @if ($mode === 'policies')
            @foreach ($policyColumns as $column)
              <th class="perm-col-head" title="{{ $column['applies'] }}">
                {{ $column['label'] }}
                <div class="text-muted fw-normal">{{ $column['model'] }}::{{ $column['ability'] }}</div>
              </th>
            @endforeach
          @else
            @foreach ($toolColumns as $column)
              <th class="perm-col-head" title="{{ $column['rule'] }}">
                <code>{{ $column['name'] }}</code>
                <div><span class="badge bg-label-secondary perm-group-chip">{{ $column['group'] }}</span></div>
              </th>
            @endforeach
          @endif
        </tr>
      </thead>
      <tbody>
        @forelse ($users as $row)
          <tr>
            <td class="sticky-col">
              <div class="fw-semibold">{{ $row['name'] }}</div>
              <div class="text-muted small">{{ $row['email'] }}</div>
              @if ($row['is_owner'])
                <span class="badge bg-label-warning">owner</span>
              @endif
              @if ($row['has_full_tool_access'])
                <span class="badge bg-label-success">staff CRM</span>
              @elseif ($row['uses_customer_prompts'])
                <span class="badge bg-label-info">customer prompts</span>
              @endif
            </td>
            <td class="sticky-meta small">
              <div>
                @forelse ($row['spatie_roles'] as $role)
                  <span class="badge bg-label-primary me-1">{{ $role }}</span>
                @empty
                  <span class="text-muted">—</span>
                @endforelse
              </div>
              <div class="text-muted mt-1">
                pivot: {{ $row['team_pivot_role'] ?? '—' }}
              </div>
            </td>

            @if ($mode === 'policies')
              @foreach ($policyColumns as $column)
                @php $cell = $row['policies'][$column['key']] ?? ['allowed' => false, 'applies_via' => '']; @endphp
                <td class="{{ $cell['allowed'] ? 'perm-cell-yes' : 'perm-cell-no' }}"
                    title="{{ $cell['applies_via'] }}">
                  {{ $cell['allowed'] ? '✓' : '✗' }}
                </td>
              @endforeach
            @else
              @php
                $bucket = match ($mode) {
                  'tools_whatsapp' => 'tools_whatsapp_customer',
                  'tools_catalog' => 'tools_catalog',
                  default => 'tools_staff',
                };
              @endphp
              @foreach ($toolColumns as $column)
                @php $cell = $row[$bucket][$column['name']] ?? ['allowed' => false, 'deny_reason' => null]; @endphp
                <td class="{{ $cell['allowed'] ? 'perm-cell-yes' : 'perm-cell-no' }}"
                    title="{{ $cell['allowed'] ? ($column['surfaces']['staff_backend_api'] ?? $column['rule']) : ($cell['deny_reason'] ?? $column['rule']) }}">
                  {{ $cell['allowed'] ? '✓' : '✗' }}
                </td>
              @endforeach
            @endif
          </tr>
        @empty
          <tr>
            <td colspan="3" class="p-4 text-muted">{{ __('No hay usuarios en este equipo.') }}</td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>
@endif
@endsection
