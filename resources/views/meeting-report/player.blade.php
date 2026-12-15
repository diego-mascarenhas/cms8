<section id="reproductor" class="card my-4 d-print-none" tabindex="-1">
    <div class="card-body bg-dark rounded-top">
        <div class="d-flex flex-wrap align-items-center gap-2 justify-content-between mb-3">
            <h2 class="h4 text-white mb-0">Línea de tiempo</h2>
            <div class="font-monospace text-white fs-5">
                <output id="position" for="timeline" class="text-info" aria-live="off">00:00</output> / {{ $clock($journal['duration']) }}
            </div>
        </div>
        @if ($report->share_media && ($report->video_path || $report->audio_path))
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    @if ($report->video_path && $report->audio_path)
                        <div class="d-flex justify-content-center gap-2 mb-3">
                            <button type="button" data-track="video" aria-pressed="true" class="btn btn-sm btn-light">Vídeo</button>
                            <button type="button" data-track="audio" aria-pressed="false" class="btn btn-sm btn-outline-light">Solo audio</button>
                        </div>
                    @endif
                    @if ($report->video_path)
                        <video id="video" class="w-100 rounded" controls preload="metadata" playsinline aria-label="Vídeo de la reunión"
                            src="{{ route('meeting-report.media', [$token, 'video']) }}"></video>
                    @endif
                    @if ($report->audio_path)
                        <audio id="audio" class="w-100" controls preload="metadata" aria-label="Audio de la reunión"
                            src="{{ route('meeting-report.media', [$token, 'audio']) }}" @if ($report->video_path) hidden @endif></audio>
                    @endif
                </div>
            </div>
        @endif
        <label class="text-white small" for="timeline">Mueve el control o elige una marca de tiempo para consultar ese momento.</label>
        <div class="d-flex gap-3 align-items-center mt-2">
            <button type="button" class="btn btn-sm btn-outline-light text-nowrap" data-step="-10" aria-label="Retroceder 10 segundos">−10 s</button>
            <input id="timeline" type="range" class="form-range" min="0" max="{{ $journal['duration'] }}" step="any" value="0">
            <button type="button" class="btn btn-sm btn-outline-light text-nowrap" data-step="10" aria-label="Avanzar 10 segundos">+10 s</button>
        </div>
    </div>
    <div class="card-body row g-4">
        <div @class(['col-lg-6' => !$chatOnly, 'col-12' => $chatOnly])>
            @unless ($chatOnly)
                <h3 class="h5">Voces y subtítulos</h3>
                <div id="speaking" class="fs-5 mb-3">Sin voz detectada</div>
                <details>
                    <summary>Últimos subtítulos recibidos</summary>
                    <div id="captions" class="mt-2"></div>
                </details>
            @endunless
            <h3 @class(['h5', 'border-top pt-3 mt-3' => !$chatOnly])>Chat de LiveKit</h3>
            <div id="chat"></div>
        </div>
        @unless ($chatOnly)
            <div class="col-lg-6">
                <h3 class="h5">Análisis hasta este momento</h3>
                <div id="current-analysis"></div>
            </div>
        @endunless
    </div>
</section>
