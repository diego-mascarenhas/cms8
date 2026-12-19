<?php

namespace App\Http\Requests\Api;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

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
            'action' => ['required', 'string', 'in:client,schedule,invite,confirm,book'],
            'name' => [$action === 'client' ? 'required' : 'prohibited', 'string', 'max:255'],
            'email' => [$action === 'client' ? 'required' : 'prohibited', 'email:rfc', 'max:255'],
            'title' => [in_array($action, ['schedule', 'book'], true) ? 'required' : 'prohibited', 'string', 'max:255'],
            'template' => [in_array($action, ['schedule', 'invite', 'book'], true) ? 'required' : 'prohibited', 'string', 'max:64'],
            'participants' => [in_array($action, ['schedule', 'invite', 'book'], true) ? 'required' : 'prohibited', 'array', 'min:1', 'max:40'],
            'participants.*' => ['required', 'string', 'regex:/^[cu]:[1-9][0-9]*$/'],
            'slots' => [$action === 'schedule' ? 'required' : 'prohibited', 'array', 'min:1', 'max:12'],
            'slots.*.start' => ['required', 'date'],
            'slots.*.end' => ['required', 'date'],
            'start' => [$action === 'book' ? 'required' : 'prohibited', 'date'],
            'end' => [$action === 'book' ? 'required' : 'prohibited', 'date'],
            'invitation_url' => [$action === 'invite' ? 'required' : 'prohibited', 'string', 'max:2048'],
            'poll_id' => [$action === 'confirm' ? 'required' : 'prohibited', 'integer', 'min:1'],
            'slot_id' => [$action === 'confirm' ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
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
            'email.required' => 'Ingresá el correo del cliente.',
            'name.required' => 'Ingresá el nombre del cliente.',
        ];
    }
}
