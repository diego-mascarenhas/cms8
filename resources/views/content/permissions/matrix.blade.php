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
    background-clip: padding-box;
  }
  .perm-matrix thead th {
    position: sticky;
    top: 0;
    z-index: 2;
    background-color: #f5f5f9;
    font-weight: 600;
  }
  .perm-matrix .sticky-col {
    position: sticky;
    left: 0;
    z-index: 3;
    width: 260px;
    min-width: 260px;
    max-width: 260px;
    white-space: normal;
    overflow: hidden;
    background-color: #fff;
    box-shadow: 4px 0 8px -4px rgba(34, 48, 62, .18);
  }
  .perm-matrix thead .sticky-col {
    z-index: 5;
    background-color: #f5f5f9;
  }
  .perm-matrix tbody .sticky-col {
    z-index: 3;
    background-color: #fff;
  }
  .perm-cell-yes {
    background-color: #e8f9f1;
    color: #28c76f;
    text-align: center;
    font-weight: 600;
  }
  .perm-cell-no {
    background-color: #fceaea;
    color: #ea5455;
    text-align: center;
    font-weight: 600;
  }
  .perm-col-head {
    max-width: 140px;
    min-width: 110px;
    white-space: normal;
    line-height: 1.2;
    font-size: .75rem;
  }
  .perm-group-chip {
    font-size: .65rem;
    letter-spacing: .02em;
  }
  html[data-bs-theme="dark"] .perm-matrix thead th,
  html[data-bs-theme="dark"] .perm-matrix thead .sticky-col {
    background-color: #25293c;
  }
  html[data-bs-theme="dark"] .perm-matrix .sticky-col,
  html[data-bs-theme="dark"] .perm-matrix tbody .sticky-col {
    background-color: #2f3349;
  }
  html[data-bs-theme="dark"] .perm-cell-yes {
    background-color: rgba(40, 199, 111, .2);
  }
  html[data-bs-theme="dark"] .perm-cell-no {
    background-color: rgba(234, 84, 85, .2);
  }
</style>
@endsection

@section('content')
@php
  $mode = in_array($viewMode, ['policies', 'tools_staff', 'tools_whatsapp', 'tools_catalog', 'legend'], true)
    ? $viewMode
    : 'policies';
  $rows = $matrix['users'];
  $policyColumns = $matrix['policy_columns'];
  $toolColumns = $matrix['tool_columns'];
  $meta = $matrix['meta'] ?? ['scope' => 'roles', 'q' => '', 'role_count' => count($rows), 'user_matches' => 0];
  $isUserScope = ($meta['scope'] ?? 'roles') === 'user';
  $queryBase = array_filter([
    'view' => $mode,
    'q' => $meta['q'] !== '' ? $meta['q'] : null,
  ], fn ($v) => $v !== null);
@endphp

<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
  <div class="d-flex flex-column justify-content-center">
    <h4 class="mb-1 mt-3">{{ __('Permissions') }}</h4>
    <p class="text-muted mb-0">
      {{ __('Matriz en vivo del equipo') }}
      <strong>{{ $matrix['team']['name'] }}</strong>
      — {{ __('roles, policies, tools (backend + API)') }}
      <span class="d-block small">
        @if ($isUserScope)
          {{ $meta['user_matches'] }} {{ __('usuario(s) encontrado(s)') }}
        @else
          {{ $meta['role_count'] }} {{ __('perfiles de rol') }}
        @endif
      </span>
    </p>
  </div>
  <div class="d-flex align-content-center flex-wrap gap-2 mt-3 mt-md-0">
    @if ($mode !== 'legend')
      <a href="{{ route('permissions.export', $queryBase) }}" class="btn btn-label-secondary">
        <i class="ti ti-file-spreadsheet me-1"></i>{{ __('Export CSV') }}
      </a>
    @endif
    <a href="{{ route('permissions.json', array_merge($queryBase, ['view' => $mode === 'legend' ? 'all' : $mode])) }}" class="btn btn-label-primary" target="_blank" rel="noopener">
      <i class="ti ti-code me-1"></i>JSON
    </a>
  </div>
</div>

<form method="get" action="{{ route('permissions.index') }}" class="card card-body mb-3 py-2">
  <input type="hidden" name="view" value="{{ $mode }}">
  <div class="row g-2 align-items-center">
    <div class="col-md-9">
      <input type="search" name="q" value="{{ $meta['q'] }}" class="form-control" placeholder="{{ __('Buscar un usuario por nombre o email (opcional)') }}" />
    </div>
    <div class="col-md-3 d-flex gap-2">
      <button type="submit" class="btn btn-primary">{{ __('Buscar') }}</button>
      @if ($meta['q'] !== '')
        <a href="{{ route('permissions.index', ['view' => $mode]) }}" class="btn btn-label-secondary">{{ __('Ver roles') }}</a>
      @endif
    </div>
  </div>
</form>

<div class="mb-3 d-flex flex-wrap gap-2">
  <a href="{{ route('permissions.index', array_merge($queryBase, ['view' => 'policies'])) }}"
     class="btn btn-sm {{ $mode === 'policies' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Políticas / Gates') }}
  </a>
  <a href="{{ route('permissions.index', array_merge($queryBase, ['view' => 'tools_staff'])) }}"
     class="btn btn-sm {{ $mode === 'tools_staff' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · Backend + API') }}
  </a>
  <a href="{{ route('permissions.index', array_merge($queryBase, ['view' => 'tools_whatsapp'])) }}"
     class="btn btn-sm {{ $mode === 'tools_whatsapp' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · WhatsApp cliente') }}
  </a>
  <a href="{{ route('permissions.index', array_merge($queryBase, ['view' => 'tools_catalog'])) }}"
     class="btn btn-sm {{ $mode === 'tools_catalog' ? 'btn-primary' : 'btn-label-secondary' }}">
    {{ __('Tools · Catálogo') }}
  </a>
  <a href="{{ route('permissions.index', array_merge($queryBase, ['view' => 'legend'])) }}"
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
      @if ($isUserScope)
        {{ __('Mostrando permisos del usuario buscado.') }}
      @else
        {{ __('Una fila por perfil de rol (Spatie + pivot). Buscá un usuario para ver solo el suyo.') }}
      @endif
      @if ($mode === 'policies')
        {{ __('Celdas = Gate/Policy. Backend y API Sanctum comparten el resultado.') }}
      @elseif ($mode === 'tools_staff')
        {{ __('Celdas = tools staff (web + /api/assistant/*).') }}
      @elseif ($mode === 'tools_whatsapp')
        {{ __('Celdas = allowlist WhatsApp cliente.') }}
      @else
        {{ __('Celdas = schemas expuestos en flujo catálogo.') }}
      @endif
      <span class="ms-2">✓ {{ __('permitido') }} · ✗ {{ __('denegado') }} · hover = motivo</span>
    </div>
  </div>

  <div class="perm-matrix-wrap">
    <table class="perm-matrix">
      <thead>
        <tr>
          <th class="sticky-col">{{ $isUserScope ? __('Usuario') : __('Rol') }}</th>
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
        @forelse ($rows as $row)
          <tr>
            <td class="sticky-col">
              @if ($isUserScope)
                <div class="fw-semibold">{{ $row['name'] }}</div>
                <div class="text-muted small">{{ $row['email'] }}</div>
              @else
                <div class="fw-semibold">{{ $row['name'] }}</div>
                <div class="text-muted small">{{ $row['member_count'] }} {{ __('miembros') }}</div>
              @endif
              <div class="mt-1">
                @foreach ($row['spatie_roles'] as $role)
                  <span class="badge bg-label-primary me-1">{{ $role }}</span>
                @endforeach
                @if ($row['team_pivot_role'])
                  <span class="badge bg-label-secondary me-1">pivot:{{ $row['team_pivot_role'] }}</span>
                @endif
                @if ($row['is_owner'])
                  <span class="badge bg-label-warning">owner</span>
                @endif
                @if ($row['has_full_tool_access'])
                  <span class="badge bg-label-success">staff CRM</span>
                @elseif ($row['uses_customer_prompts'])
                  <span class="badge bg-label-info">customer prompts</span>
                @endif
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
            <td colspan="3" class="p-4 text-muted">
              @if ($isUserScope)
                {{ __('Ningún usuario coincide con la búsqueda.') }}
              @else
                {{ __('No hay roles en este equipo.') }}
              @endif
            </td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>
@endif
@endsection
