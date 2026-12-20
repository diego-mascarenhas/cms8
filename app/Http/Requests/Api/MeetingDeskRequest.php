<?php

namespace App\Http\Requests\Api;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Models\ContactWeeklyAvailability;
use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class MeetingDeskRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->current_team_id && $user->currentTeam
            && AssignableTeamUsers::includes($user, $user->currentTeam)
            && EnsureGrowhitWorkspace::playableTeam($user)->hasModule('meetings');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $scope = [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
        ];
        if ($this->isMethod('GET'))
        {
            return $scope;
        }

        $action = $this->input('action');

        return $scope + [
            'action' => ['required', 'string', 'in:client,schedule,invite,confirm,book,hours'],
            'name' => [$action === 'client' ? 'required' : 'prohibited', 'string', 'max:255'],
            'surname' => [$action === 'client' ? 'nullable' : 'prohibited', 'string', 'max:255'],
            'email' => [$action === 'client' ? 'required' : 'prohibited', 'email:rfc', 'max:255'],
            'phone' => [$action === 'client' ? 'nullable' : 'prohibited', 'string', 'max:40'],
            'title' => [in_array($action, ['schedule', 'book'], true) ? 'required' : 'prohibited', 'string', 'max:255'],
            'template' => [in_array($action, ['schedule', 'invite', 'book'], true) ? 'required' : 'prohibited', 'string', 'max:64'],
            'participants' => [in_array($action, ['schedule', 'invite', 'book'], true) ? 'required' : 'prohibited', 'array', 'min:1', 'max:40'],
            'participants.*' => ['required', 'string', 'regex:/^[cu]:[1-9][0-9]*$/'],
            'slots' => match ($action)
            {
                'schedule' => ['required', 'array', 'min:1', 'max:12'],
                'hours' => ['present', 'array', 'max:42'],
                default => ['prohibited'],
            },
            'slots.*.start' => [$action === 'schedule' ? 'required' : 'prohibited', 'date'],
            'slots.*.end' => [$action === 'schedule' ? 'required' : 'prohibited', 'date'],
            'slots.*.weekday' => [$action === 'hours' ? 'required' : 'prohibited', 'string', 'in:'.implode(',', ContactWeeklyAvailability::WEEKDAYS)],
            'slots.*.start_time' => [$action === 'hours' ? 'required' : 'prohibited', 'date_format:H:i'],
            'slots.*.end_time' => [$action === 'hours' ? 'required' : 'prohibited', 'date_format:H:i'],
            'monday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'tuesday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'wednesday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'thursday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'friday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'saturday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'sunday' => [$action === 'hours' ? 'required' : 'prohibited', 'boolean'],
            'start' => [$action === 'book' ? 'required' : 'prohibited', 'date'],
            'end' => [$action === 'book' ? 'required' : 'prohibited', 'date'],
            'invitation_url' => [$action === 'invite' ? 'required' : 'prohibited', 'string', 'max:2048'],
            'poll_id' => [$action === 'confirm' ? 'required' : 'prohibited', 'integer', 'min:1'],
            'slot_id' => [$action === 'confirm' ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void
        {
            if ($this->input('action') !== 'hours')
            {
                return;
            }

            $slots = $this->input('slots');
            if (! is_array($slots))
            {
                return;
            }

            $byDay = [];
            foreach ($slots as $index => $slot)
            {
                if (! is_array($slot))
                {
                    continue;
                }
                $start = (string) ($slot['start_time'] ?? '');
                $end = (string) ($slot['end_time'] ?? '');
                $weekday = (string) ($slot['weekday'] ?? '');
                if ($start === '' || $end === '' || $end <= $start)
                {
                    $validator->errors()->add('slots.'.$index.'.end_time', 'La hora de fin tiene que ser posterior a la de inicio.');

                    continue;
                }
                foreach ($byDay[$weekday] ?? [] as $existing)
                {
                    if ($start < $existing['end_time'] && $existing['start_time'] < $end)
                    {
                        $validator->errors()->add('slots.'.$index.'.start_time', 'Las franjas del mismo día no pueden superponerse.');
                    }
                }
                $byDay[$weekday][] = ['start_time' => $start, 'end_time' => $end];
            }
        });
    }

    protected function passedValidation(): void
    {
        abort_unless($this->integer('teamId') === (int) $this->user()->current_team_id
            && $this->integer('userId') === (int) $this->user()->id, 409);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'participants.required' => 'Elegí al menos una persona.',
            'slots.required' => 'Indicá al menos una fecha.',
            'template.required' => 'Elegí el tipo de reunión.',
            'email.required' => 'Ingresá el correo del lead.',
            'name.required' => 'Ingresá el nombre del lead.',
        ];
    }
}
