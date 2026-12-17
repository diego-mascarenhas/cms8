<?php

namespace App\Http\Requests;

use App\Models\CalendarEvent;
use App\Support\MeetRoomLink;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class CalendarEventRequest extends FormRequest
{
    private ?string $draftRoom = null;

    public function authorize(): bool
    {
        $user = $this->user();
        $event = $this->route('event');

        return $user->currentTeam && ($event
            ? (int) $event->team_id === (int) $user->currentTeam->id && $user->can('update', $event)
            : $user->can('create', CalendarEvent::class));
    }

    /** @return array<string, array|string> */
    public function rules(): array
    {
        $event = $this->route('event');
        $presence = $event ? ['sometimes', 'required'] : ['required'];
        $allDay = $this->boolean('all_day', $event?->all_day ?? false);

        return [
            'title' => [...$presence, 'string', 'max:255'],
            'start' => [...$presence, 'date'],
            'end' => [...$presence, 'date', $allDay ? 'after_or_equal:start' : 'after:start'],
            'all_day' => 'boolean',
            'url' => 'nullable|string|max:2048',
            'label' => 'nullable|string|max:64',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'guests' => 'nullable|array',
            'guests.*' => 'integer|exists:contacts,id',
            'meeting_room' => 'missing',
            'meeting_objectives' => ['nullable', 'array', 'list', 'max:12'],
            'meeting_objectives.*' => CalendarEvent::OBJECTIVE_RULES,
        ];
    }

    protected function passedValidation(): void
    {
        $event = $this->route('event');
        $url = $this->validated('url', $event?->url);
        if ($url !== $event?->url && preg_match('/#(?:calendar|guest)\./i', rawurldecode((string) $url)))
        {
            $this->draftRoom = MeetRoomLink::draftRoom($this->user(), $url);
            if (! $this->draftRoom || ! $this->canUseObjectives())
            {
                throw ValidationException::withMessages(['url' => 'Elegí un horario y usá «Crear sala» para generar un enlace nuevo.']);
            }
        }

        if ($this->validated('meeting_objectives') && ! $this->canUseObjectives())
        {
            throw ValidationException::withMessages([
                'meeting_objectives' => 'Los objetivos requieren un evento con hora y una sala gestionada del equipo.',
            ]);
        }
    }

    public function draftRoom(): ?string
    {
        return $this->draftRoom;
    }

    public function canUseObjectives(): bool
    {
        $event = $this->route('event');
        $url = $this->validated('url', $event?->url);
        $keepsRoom = $event ? $event->meeting_room && $url === $event->url : blank($url);

        return ! $this->boolean('all_day', $event?->all_day ?? false)
            && ($this->draftRoom !== null || $keepsRoom)
            && CalendarEvent::supportsManagedMeetings($this->user()->currentTeam);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'meeting_room.missing' => 'La sala la asigna el calendario.',
            'meeting_objectives.array' => 'Enviá una lista de objetivos.',
            'meeting_objectives.list' => 'Enviá una lista de objetivos.',
            'meeting_objectives.max' => 'Podés guardar hasta 12 objetivos.',
            'meeting_objectives.*.required' => 'No se admiten objetivos vacíos.',
            'meeting_objectives.*.string' => 'Cada objetivo debe ser un texto.',
            'meeting_objectives.*.max' => 'Cada objetivo puede tener hasta 240 caracteres.',
            'meeting_objectives.*.not_regex' => 'Escribí un solo objetivo por línea.',
        ];
    }
}
