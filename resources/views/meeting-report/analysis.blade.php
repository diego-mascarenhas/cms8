<article data-snapshot="{{ $snapshot['received'] }}" data-final="{{ (int) $snapshot['final'] }}">
    <h3 class="h5 mb-2">{{ $snapshot['topic'] }}</h3>
    <p class="lh-lg">{!! nl2br(e($snapshot['summary'])) !!}</p>
    @php
        $topics = $snapshot['topics'] ?? [];
        $grouped = collect($topics)->pluck('items')->collapse();
        $remaining = collect($snapshot['items'])->reject(fn (array $item): bool => $grouped->containsStrict($item));
    @endphp
    @if ($topics)
        <h4 class="h5">Conclusiones por tema</h4>
    @endif
    @foreach ([...$topics, ['items' => $remaining]] as $group)
        @if (isset($group['title']))
            <h5 class="h6 mt-3">{{ $group['title'] }}</h5>
            <p>{!! nl2br(e($group['conclusion'])) !!}</p>
        @elseif ($topics && $remaining->isNotEmpty())
            <h5 class="h6 mt-3">Otros puntos</h5>
        @endif
        @foreach ($group['items'] as $item)
            <div class="border-top py-2">
                @include('meeting-report.time', ['at' => $item['at']])
                <strong class="ms-1">{{ $labels[$item['kind']] ?? 'Nota' }}</strong>
                @if (!empty($item['owner']))
                    <span class="text-muted"> · Responsable: {{ $item['owner'] }}</span>
                @endif
                <div class="mt-1">{!! nl2br(e($item['text'])) !!}</div>
            </div>
        @endforeach
    @endforeach
</article>
