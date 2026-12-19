<?php

namespace App\Http\Requests\Api;

use App\Http\Middleware\EnsureGrowhitWorkspace;
use App\Support\AssignableTeamUsers;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class GrowhitLiveMeetingRequest extends FormRequest
{
    private const PCM_BYTES_PER_SECOND = 32000;

    private int $audioSeconds;

    public function authorize(): bool
    {
        $user = $this->user();

        // Do not let playableTeamFor switch workspaces during a live meeting.
        return $user->current_team_id && $user->currentTeam
            && AssignableTeamUsers::includes($user, $user->currentTeam)
            && EnsureGrowhitWorkspace::activeTeam($user)->hasModule('meetings');
    }

    public function validationData(): array
    {
        $data = $this->json()->all();
        $turns = $data['turns'] ?? null;
        if (is_array($turns) && (count($turns) > 240 || strlen($this->getContent()) > 64000))
        {
            throw ValidationException::withMessages(['turns' => 'La transcripción es demasiado extensa.']);
        }

        return $data;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $scope = [
            'team_id' => ['required', 'integer:strict', 'min:1'],
            'user_id' => ['required', 'integer:strict', 'min:1'],
        ];

        if ($this->routeIs('api.growhit-game.meetings.live-turn'))
        {
            return $scope + [
                'language' => ['required', 'string', 'in:es'],
                'audio' => ['bail', 'required', 'string', 'max:640000', $this->validateAudio(...)],
            ];
        }

        if ($this->routeIs('api.growhit-game.meetings.scheduled', 'api.growhit-game.meetings.close'))
        {
            return $scope + ['room' => ['required', 'uuid']];
        }

        return $scope + [
            'room' => ['sometimes', 'required', 'uuid'],
            'final' => ['required', 'boolean:strict'],
            'turns' => ['required', 'array', 'list'],
            'turns.*' => ['required', 'array:speaker,start,end,text'],
            'turns.*.speaker' => ['required', 'string', 'max:255', 'not_regex:/\x00/'],
            'turns.*.start' => ['required', 'numeric:strict', 'between:0,86400'],
            'turns.*.end' => ['required', 'numeric:strict', 'between:0,86400', 'gte:turns.*.start'],
            'turns.*.text' => ['required', 'string', 'max:16000', 'not_regex:/\x00/'],
        ];
    }

    private function validateAudio(string $attribute, string $audio, Closure $fail): void
    {
        $pcm = base64_decode($audio, true);
        $bytes = $pcm === false ? 0 : strlen($pcm);
        if ($bytes < self::PCM_BYTES_PER_SECOND / 2 || $bytes > self::PCM_BYTES_PER_SECOND * 15
            || $bytes % 2 !== 0 || base64_encode($pcm) !== $audio)
        {
            $fail('Enviá entre 0,5 y 15 segundos de audio PCM mono de 16 bits a 16 kHz en base64.');

            return;
        }

        $this->audioSeconds = (int) ceil($bytes / self::PCM_BYTES_PER_SECOND);
    }

    public function audioSeconds(): int
    {
        return $this->audioSeconds;
    }

    protected function passedValidation(): void
    {
        abort_unless($this->validated('team_id') === (int) $this->user()->current_team_id
            && $this->validated('user_id') === (int) $this->user()->id, 409);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'language.in' => 'Solo se admite audio en español.',
            'audio.required' => 'Enviá el audio de una intervención.',
            'room.uuid' => 'El identificador de la sala no es válido.',
            'turns.required' => 'Enviá al menos una intervención.',
            'turns.*.end.gte' => 'El final de la intervención no puede ser anterior a su inicio.',
        ];
    }
}
