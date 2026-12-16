@php
    $channels = [
        'public_chat' => 'Chat del enlace', 'chat' => 'Chat del equipo', 'email' => 'Correo electrónico',
        'whatsapp' => 'WhatsApp', 'phone' => 'Llamada', 'other' => 'Otro canal',
    ];
@endphp
@forelse ($contributions as $message)
    <article class="py-3 border-top">
        <header class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <strong>{{ $message->author }}</strong>
            <span class="badge bg-label-dark">{{ $channels[$message->channel] ?? 'Otro canal' }}</span>
            @if ($message->channel === 'public_chat')
                <small class="text-muted">Nombre no verificado</small>
            @endif
            <time class="small ms-md-auto" datetime="{{ $message->occurred_at->toIso8601String() }}">
                {{ $message->occurred_at->format('d/m/Y · H:i T') }}
            </time>
        </header>
        @if ($message->topic !== null)
            <p class="border-start border-3 border-info ps-2 mb-2 small">
                <strong>{{ $message->topic }}</strong>@if ($message->point !== null) · {{ $message->point }}@endif
            </p>
        @endif
        <p class="mb-0">{!! nl2br(e($message->text)) !!}</p>
    </article>
@empty
    <p class="text-muted">Todavía no hay aportes posteriores a la reunión.</p>
@endforelse
