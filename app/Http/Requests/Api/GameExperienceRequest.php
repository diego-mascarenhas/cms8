<?php

namespace App\Http\Requests\Api;

use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GameExperienceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->currentTeam && AssignableTeamUsers::includes($user, $user->currentTeam);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    protected function passedValidation(): void
    {
        abort_unless($this->integer('teamId') === (int) $this->user()->currentTeam->id
            && $this->integer('userId') === (int) $this->user()->id, 409);
    }

    public function messages(): array
    {
        return ['page.min' => __('The first page is 1.')];
    }
}
