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
    <div id="messages">@include('meeting-report.contributions')</div>
    @unless ($print)
        <p id="refresh-status" class="small d-print-none" role="status"></p>
        @if ($report->allow_comments)
            <form class="card card-body d-print-none" method="post" action="{{ route('meeting-report.comment', $token) }}">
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
