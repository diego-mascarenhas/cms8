@if (! empty($office['people']))
    <div class="card mb-4" id="demo-office-floor" wire:key="demo-office-floor">
        <div class="card-header d-flex flex-column flex-md-row justify-content-between gap-2">
            <div>
                <h5 class="card-title mb-1">Oficina en vivo</h5>
                <p class="text-muted mb-0">Cada avatar está en su área y camina a otra sección cuando hay reunión o recorrido.</p>
            </div>
            <div class="text-md-end">
                <span class="badge bg-label-primary" id="demo-office-status">Preparando recorrido…</span>
            </div>
        </div>
        <div class="card-body">
            <div class="demo-office-map" id="demo-office-map">
                @foreach ($office['rooms'] as $room)
                    <div class="demo-office-room" data-room-id="{{ $room['id'] }}" style="--room-color: {{ $room['color'] }};">
                        <div class="demo-office-room-name">{{ $room['name'] }}</div>
                        <div class="demo-office-room-slots" data-room-slots="{{ $room['id'] }}"></div>
                    </div>
                @endforeach
                <div class="demo-office-room demo-office-meeting" data-room-id="meeting">
                    <div class="demo-office-room-name">Sala de reuniones</div>
                    <div class="demo-office-room-slots" data-room-slots="meeting"></div>
                </div>
            </div>
            <div class="demo-office-people" id="demo-office-people">
                @foreach ($office['people'] as $person)
                    <button type="button"
                        class="demo-office-avatar"
                        data-person-id="{{ $person['id'] }}"
                        data-home-room="{{ $person['room_id'] }}"
                        data-home-name="{{ $person['room'] }}"
                        data-person-name="{{ $person['name'] }}"
                        title="{{ $person['name'] }} · {{ $person['position'] }}">
                        <img src="{{ $person['avatar'] }}" alt="{{ $person['name'] }}" width="44" height="44">
                        <span>{{ \Illuminate\Support\Str::before($person['name'], ' ') }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    </div>
    <script>
        window.CMS8_DEMO_OFFICE = @json($office);
    </script>
    <script src="{{ asset('js/demo-office-floor.js') }}"></script>
@endif
