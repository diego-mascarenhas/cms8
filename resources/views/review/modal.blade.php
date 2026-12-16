<form class="d-flex flex-column overflow-hidden" data-review-form action="{{ $item ? route('reviews.update', $item->id) : route('reviews.store', [$type->value, $target->id]) }}" method="post">
    @csrf
    @if ($item)
        @method('PATCH')
    @endif
    <div class="modal-header">
        <h5 class="modal-title" id="review-title">{{ $item ? 'Revisión #'.$item->id : 'Marcar para revisión' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
    </div>
    <div class="modal-body d-flex flex-column gap-3">
        <div class="d-flex align-items-center gap-3">
            <div class="avatar flex-shrink-0"><span class="avatar-initial rounded bg-label-primary"><i class="ti ti-pin"></i></span></div>
            <div class="text-break">
                <small class="text-muted">{{ $type->label() }} @if($item) · Creada por {{ $item->creator?->name }} @endif</small>
                <div class="fw-medium">{{ $type->title($target) }}</div>
                @if($target instanceof \App\Models\ServiceSync && $target->amount_total !== null)
                    <small>
                        {{ \App\Helpers\Helpers::formatDecimal((float) $target->amount_total) }} {{ strtoupper((string) $target->price_currency) }}
                        @if ($frequency = $target->clientFrequencyLabel()) · {{ $frequency }} @endif
                    </small>
                @endif
            </div>
        </div>
        @if ($owner)
            <div>
                <label class="form-label" for="review-note">Motivo (opcional)</label>
                <textarea class="form-control" id="review-note" rows="3" name="note" maxlength="2000"
                    placeholder="¿Qué querés revisar?">{{ $item?->note }}</textarea>
            </div>
            <div class="row g-3">
                <div class="col-sm-6">
                    <label class="form-label" for="review-responsible">Responsable</label>
                    <select name="responsible_id" class="form-select" id="review-responsible" required data-self="{{ auth()->id() }}">
                        @if ($item && !$members->has($item->responsible_id))
                            <option value="" selected disabled>Elegí responsable</option>
                        @endif
                        @foreach($members as $id => $name)
                            <option value="{{ $id }}" @selected($id == ($item?->responsible_id ?? auth()->id()))>{{ $id == auth()->id() ? 'Yo' : $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="review-shared">Visibilidad</label>
                    <select name="shared" class="form-select" id="review-shared">
                        <option value="0">Personal · solo yo</option>
                        <option value="1" @selected($item?->shared)>Equipo con acceso</option>
                    </select>
                </div>
                <div class="col-sm-6">
                    <label for="review-priority" class="form-label">Prioridad</label>
                    <select name="priority" id="review-priority" class="form-select">
                        @foreach(\App\Models\ReviewItem::PRIORITIES as $value => $label)
                            <option value="{{ $value }}" @selected($value === $item?->priority)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6">
                    <label for="review-reminder" class="form-label">Recordatorio · hora local</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="review-reminder" name="remind_at"
                            placeholder="dd/mm/aaaa hh:mm" autocomplete="off" data-time="{{ $item?->remind_at?->toIso8601String() }}">
                        <button type="button" class="btn btn-outline-secondary px-2" data-clear-date aria-label="Quitar recordatorio" title="Quitar recordatorio">
                            <i class="ti ti-x ti-sm" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>
        @else
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span>{{ $item->responsible?->name }}</span>
                <span class="badge bg-label-secondary">{{ \App\Models\ReviewItem::PRIORITIES[$item->priority] }}</span>
                <span class="badge bg-label-primary">{{ \App\Models\ReviewItem::STATUSES[$item->status] }}</span>
            </div>
            @if (filled($item->note))
                <p class="text-break mb-0">{!! nl2br(e($item->note)) !!}</p>
            @endif
        @endif
        @if ($item)
            @foreach ($item->comments as $comment)
                <div class="border-start border-primary ps-3 text-break">
                    <small class="text-muted">{{ $comment->author?->name }} · {{ $comment->created_at->format('d/m/Y H:i') }}</small>
                    <div>{!! nl2br(e($comment->body)) !!}</div>
                </div>
            @endforeach
            @if ($editable)
                <div>
                    <label for="review-status" class="form-label">Estado</label>
                    <select name="status" id="review-status" class="form-select">
                        @foreach(\App\Models\ReviewItem::STATUSES as $value => $label)
                            <option value="{{ $value }}" @selected($item->status === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="review-comment" class="form-label">Agregar comentario</label>
                    <textarea id="review-comment" name="comment" maxlength="2000" rows="2" class="form-control"></textarea>
                </div>
            @endif
        @endif
        <div role="alert" data-review-error class="alert alert-danger d-none mb-0"></div>
    </div>
    <div class="modal-footer">
        @if ($item?->hasAlertFor(auth()->user()))
            <button type="button" class="btn btn-text-primary me-auto" data-review-read="{{ route('reviews.read', $item->id) }}">Marcar aviso leído</button>
        @endif
        <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">{{ $editable ? 'Cancelar' : 'Cerrar' }}</button>
        @if ($editable)
            <button type="submit" class="btn btn-primary">{{ $item ? 'Guardar cambios' : 'Guardar revisión' }}</button>
        @endif
    </div>
</form>
