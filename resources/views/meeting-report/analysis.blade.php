<article data-snapshot="{{ $snapshot['received'] }}" data-final="{{ (int) $snapshot['final'] }}">
    <h3 class="h5 mb-2">{{ $snapshot['topic'] }}</h3>
    <p class="lh-lg">{!! nl2br(e($snapshot['summary'])) !!}</p>
    @foreach ($snapshot['items'] as $item)
        <div class="border-top py-2">
            @include('meeting-report.time', ['at' => $item['at']])
            <strong class="ms-1">{{ $labels[$item['kind']] ?? 'Nota' }}</strong>
            @if (!empty($item['owner']))
                <span class="text-muted"> · Responsable: {{ $item['owner'] }}</span>
            @endif
            <div class="mt-1">{!! nl2br(e($item['text'])) !!}</div>
        </div>
    @endforeach
</article>
