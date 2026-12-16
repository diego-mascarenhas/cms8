<?php

namespace App\Http\Requests;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Support\AssignableTeamUsers;
use App\Support\MeetRoomLink;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CalendarMeetingObjectivesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return self::canGenerate($this->user());
    }

    public static function canGenerate(User $user): bool
    {
        if (! $user->current_team_id || ! $user->currentTeam || ! AssignableTeamUsers::includes($user, $user->currentTeam))
        {
            return false;
        }

        try
        {
            return CalendarEvent::supportsManagedMeetings(EnsureGrowhitWorkspace::activeTeam($user))
                && $user->can('create', CalendarEvent::class);
        } catch (AuthorizationException|HttpException)
        {
            return false;
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'team_id' => ['required', 'integer:strict', 'min:1'],
            'user_id' => ['required', 'integer:strict', 'min:1'],
            'notes' => ['required', 'string', 'max:16000', 'not_regex:/\x00/'],
            'template' => ['sometimes', 'bail', 'required', 'string', Rule::in(array_keys(config('calendar.meeting_templates')))],
            'all_day' => ['required', 'boolean:strict', 'declined'],
            'event_id' => ['nullable', 'integer:strict', 'min:1'],
            'url' => ['nullable', 'string', 'max:2048'],
        ];
    }

    protected function passedValidation(): void
    {
        $user = $this->user();
        abort_unless($this->validated('team_id') === (int) $user->current_team_id
            && $this->validated('user_id') === (int) $user->id, 409);

        $eventId = $this->validated('event_id');
        $event = $eventId ? CalendarEvent::query()->findOrFail($eventId) : null;
        if ($event)
        {
            abort_unless($user->can('update', $event), 403);
        }
        $url = $this->validated('url');
        if (! MeetRoomLink::draftRoom($user, $url) && (($event && ($event->all_day || ! $event->meeting_room)) || $url !== $event?->url))
        {
            throw ValidationException::withMessages(['url' => 'Los objetivos requieren una sala gestionada.']);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'notes.required' => 'Para generar los objetivos, escribí al menos una frase en Notas.',
            'template.*' => 'Elegí un tipo de reunión de la lista.',
            'notes.max' => 'Para generar objetivos usá hasta 16.000 caracteres en las notas.',
            'notes.not_regex' => 'Las notas contienen caracteres no válidos.',
            'all_day.declined' => 'La reunión debe tener hora.',
        ];
    }
}
