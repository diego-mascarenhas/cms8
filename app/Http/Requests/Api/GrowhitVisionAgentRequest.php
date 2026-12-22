<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Api\Concerns\ValidatesGrowhitVisionTurn;
use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionAgentRequest extends FormRequest
{
    use ValidatesGrowhitVisionTurn;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && AssignableTeamUsers::playableTeamFor($user) !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
        ] + $this->visionTurnRules();
    }

    protected function passedValidation(): void
    {
        abort_unless($this->integer('teamId') === (int) $this->user()->current_team_id
            && $this->integer('userId') === (int) $this->user()->id, 409);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->visionTurnMessages();
    }
}
