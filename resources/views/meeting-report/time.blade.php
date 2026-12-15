@if ($print)
    <span class="font-monospace">{{ $clock($at) }}</span>
@else
    <a href="#reproductor" class="btn btn-sm btn-label-dark font-monospace" data-seek="{{ $at }}"
        aria-label="Ir al minuto {{ $clock($at) }}">{{ $clock($at) }}</a>
@endif
