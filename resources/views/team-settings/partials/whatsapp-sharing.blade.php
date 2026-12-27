<div class="card mb-4" id="whatsapp-sharing">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h5 class="mb-0"><i class="ti ti-brand-whatsapp me-2"></i>{{ __('Compartir WhatsApp con otros equipos') }}</h5>
            <a href="{{ route('help.chat-assistant') }}#whatsapp-sharing">{{ __('Shared WhatsApp lines') }} <i class="ti ti-help-circle ti-sm"></i></a>
        </div>
        @if (auth()->user()->currentTeam?->is($team) && $team->canReadSharedWhatsApp(auth()->user()))
            <h6 class="mb-2">{{ __('Compartidos conmigo') }}</h6>
            @forelse ($team->sharedWhatsAppLines()->load('owner:id,name') as $source)
                <div class="d-flex flex-wrap align-items-center gap-3 py-2">
                    <div class="me-auto">
                        <strong>{{ $source->name }}</strong>
                        <small class="d-block text-muted">{{ __('Compartido por :name', ['name' => $source->owner->name]) }}</small>
                    </div>
                    <strong class="text-nowrap">+{{ $source->pivot->line_number }}</strong>
                    <span class="badge bg-label-secondary" role="status"
                          data-line-status="{{ route('chat.shared.status', [$team, $source, $source->pivot->line_number]) }}">
                        {{ __('Consultando estado…') }}
                    </span>
                </div>
            @empty
                <p class="text-muted mb-0">{{ __('Ningún otro equipo comparte su WhatsApp con este equipo.') }}</p>
            @endforelse
            <hr>
        @endif
        <h6 class="mb-2">{{ __('Comparto con') }}</h6>
        @if (!auth()->user()->ownsTeam($team))
            <p class="text-muted mb-0">{{ __('Solo el propietario de :team puede compartir esta línea. Para recibir otra línea, su propietario debe compartirla desde los ajustes del equipo de origen.', ['team' => $team->name]) }}</p>
        @elseif (!auth()->user()->currentTeam?->is($team))
            <p class="text-muted mb-0">{{ __('Cambiá a :team para administrar esta línea.', ['team' => $team->name]) }}</p>
        @else
            @php
                $number = $team->shareableWhatsAppNumber();
                $targets = $team->eligibleWhatsAppTargets()->orderBy('name')->get()->keyBy('id');
                $grants = $team->whatsappTargets()->get()->keyBy('id');
            @endphp
            @if ($number)
                <p>{{ __('Línea de :team: +:number', ['team' => $team->name, 'number' => $number]) }}</p>
                <form method="POST" action="{{ route('team-settings.chat.whatsapp-share-always', $team) }}" class="mb-3">
                    @csrf
                    <input type="hidden" name="always" value="0">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="whatsapp_share_always" name="always" value="1" @checked($team->sharesWhatsAppAlways())>
                        <label class="form-check-label" for="whatsapp_share_always">{{ __('Share always, without waiting for Ausente') }}</label>
                    </div>
                    <p class="text-muted">{{ __('When this is on, the assigned team sees this line even if About is not Ausente. It is on by default. Turn it off to share only during a detected absence.') }}</p>
                    <button type="submit" class="btn btn-primary">{{ __('Guardar') }}</button>
                </form>
                <p class="text-muted">{{ __('Authorized staff of the assigned team can read the shared threads, including earlier private messages. Clients cannot access them. The phone still receives messages.') }}</p>
            @else
                <p class="text-muted mb-0">{{ __('Para compartir, vinculá el WhatsApp de este equipo por QR en Mensajes.') }}</p>
            @endif
            @forelse (($number ? $targets : collect())->union($grants) as $target)
                @php
                    $grant = $grants->get($target->id)?->pivot;
                    $active = $grant && $targets->has($target->id) && $grant->line_number === $number && (int) $grant->shared_by === (int) $team->user_id;
                @endphp
                <div class="d-flex flex-wrap align-items-center justify-content-between border-top pt-3 mt-3 gap-2">
                    <span>{{ $target->name }}</span>
                    @if ($grant)
                        @unless ($active)
                            <span class="badge bg-label-secondary">{{ __('Permiso inactivo') }}</span>
                        @endunless
                        <form method="POST" action="{{ route('team-settings.chat.whatsapp-revoke', [$team, $target]) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-label-danger">{{ $active ? __('Dejar de compartir') : __('Eliminar permiso') }}</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('team-settings.chat.whatsapp-share', [$team, $target, $number]) }}">
                            @csrf
                            @method('PUT')
                            <button type="submit" class="btn btn-primary">{{ __('Compartir con :team', ['team' => $target->name]) }}</button>
                        </form>
                    @endif
                </div>
            @empty
                @if ($number)
                    <p class="mb-0">{{ __('No pertenecés a otro equipo como propietario o miembro del personal.') }}</p>
                @endif
            @endforelse
        @endif
    </div>
</div>
