@extends('layouts/layoutMaster')

@section('title', __('Actividad'))

@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3">
    <div class="d-flex flex-column justify-content-center">
        <h4 class="mb-1 mt-3">{{ __('Actividad') }}</h4>
        <p class="text-muted mb-0">{{ __('Embudo, WhatsApp, email y el resto de canales. También quién del equipo lo hizo.') }}</p>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
                    <th>{{ __('Fecha') }}</th>
                    <th>{{ __('Persona') }}</th>
                    <th>{{ __('Canal') }}</th>
                    <th>{{ __('Qué pasó') }}</th>
                    <th>{{ __('De nuestro equipo') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td class="text-nowrap small text-muted">{{ $row['at']->isoFormat('D MMM YYYY, HH:mm') }}</td>
                        <td>
                            @if ($row['person_url'])
                                <a href="{{ $row['person_url'] }}" class="text-body">{{ $row['person'] }}</a>
                            @else
                                <span class="text-muted">{{ $row['person'] }}</span>
                            @endif
                        </td>
                        <td><span class="badge bg-label-primary">{{ $row['channel'] }}</span></td>
                        <td>{{ \Illuminate\Support\Str::limit($row['detail'], 120) }}</td>
                        <td>
                            @if ($row['actor'])
                                {{ $row['actor'] }}
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-muted">{{ __('app.contact_interactions_chart_empty') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
