<section id="continuacion" class="border-top pt-4 mt-4">
    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
        <h2 class="h4 mb-0">Después de la reunión</h2>
        @unless ($print)
            <button id="refresh" class="btn btn-sm btn-outline-dark d-print-none" type="button"
                data-url="{{ route('meeting-report.contributions', $token) }}">
                <i class="ti ti-refresh me-1" aria-hidden="true"></i> Actualizar mensajes
            </button>
        @endunless
    </div>
    <p>La conversación continúa aquí. Los aportes de otros canales y de este enlace no modifican el registro original.</p>
    @if ($targets)
        <section id="votacion" class="card card-body mb-3 d-print-none">
            <h3 class="h5">{{ $report->allow_votes ? 'Votación por tema y punto' : '¿Sobre qué querés opinar?' }}</h3>
            @if ($report->allow_votes)
                @if ($canVote)
                    <p>Tu voto lleva tu nombre y solo se muestra en el historial privado del equipo. Podés cambiarlo mientras la votación esté abierta.</p>
                @else
                    <p>Para votar, iniciá sesión con una cuenta verificada del equipo o con el correo invitado a esta reunión y volvé a abrir el informe.</p>
                @endif
            @endif
            @error('target') <p class="alert alert-warning" role="alert">{{ $message }}</p> @enderror
            @error('vote') <p class="alert alert-warning" role="alert">{{ $message }}</p> @enderror
            @if ($report->allow_comments)
                <p class="small text-muted">Marcá el tema al que se refiere tu mensaje y escribilo en «Añadir un mensaje». Esta selección no emite un voto.</p>
                <label class="form-check">
                    <input class="form-check-input" type="radio" form="comment" name="target" value="" @checked(!old('target'))>
                    <span class="form-check-label">Comentario general</span>
                </label>
            @endif
            @foreach ($targets as $key => $target)
                <div id="vote-{{ $key }}" @class(['border-top py-2 d-flex flex-wrap align-items-center gap-2', 'ms-3' => $target['point']])>
                    <div class="flex-grow-1">
                        @if ($report->allow_comments)
                            <input class="form-check-input me-1" type="radio" form="comment" id="target-{{ $key }}"
                                name="target" value="{{ $key }}" @checked(old('target') === $key)>
                        @endif
                        <label @if ($report->allow_comments) for="target-{{ $key }}" @endif
                            @class(['fw-semibold' => !$target['point']])>
                            @if ($target['point'])<span class="text-muted">{{ $target['topic'] }} · </span>@endif
                            {{ $target['point'] ?? $target['topic'] }}
                        </label>
                    </div>
                    @if ($canVote)
                        <form action="{{ route('meeting-report.vote', $token) }}" method="post" class="d-flex flex-wrap gap-1"
                            aria-label="Votar: {{ $target['point'] ?? $target['topic'] }}">
                            @csrf
                            <input type="hidden" name="target" value="{{ $key }}">
                            @foreach ($voteOptions as $value => $label)
                                @php($selected = ($myVotes[$key] ?? null) === $value)
                                <button type="submit" name="vote" value="{{ $value }}" aria-pressed="{{ $selected ? 'true' : 'false' }}"
                                    @class(['btn btn-sm', 'btn-dark' => $selected, 'btn-outline-dark' => !$selected])>
                                    {{ $label }}
                                </button>
                            @endforeach
                        </form>
                        @if (session('saved_vote') === $key)
                            <span class="text-success small" role="status">Voto guardado</span>
                        @endif
                    @endif
                </div>
            @endforeach
        </section>
    @endif
    <div id="messages">@include('meeting-report.contributions')</div>
    @unless ($print)
        <p id="refresh-status" class="small d-print-none" role="status"></p>
        @if ($report->allow_comments)
            <form id="comment" class="card card-body d-print-none" method="post" action="{{ route('meeting-report.comment', $token) }}">
                @csrf
                <h3 class="h5">Añadir un mensaje</h3>
                <p>Quienes tengan acceso al informe verán tu mensaje y el nombre que indiques como no verificado.</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label for="author" class="form-label">Tu nombre</label>
                        <input id="author" name="author" required maxlength="100" autocomplete="name"
                            class="form-control @error('author') is-invalid @enderror"
                            value="{{ is_string(old('author')) ? old('author') : '' }}">
                        @error('author') <div class="invalid-feedback" role="alert">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-8">
                        <label for="text" class="form-label">Mensaje · máximo 2000 caracteres</label>
                        <textarea id="text" name="text" rows="3" required maxlength="2000"
                            class="form-control @error('text') is-invalid @enderror">{{ is_string(old('text')) ? old('text') : '' }}</textarea>
                        @error('text') <div class="invalid-feedback" role="alert">{{ $message }}</div> @enderror
                    </div>
                </div>
                <button type="submit" class="btn btn-dark align-self-end mt-3">Publicar mensaje</button>
            </form>
        @else
            <p class="small text-muted">Los mensajes desde este enlace están desactivados.</p>
        @endif
    @endunless
</section>
