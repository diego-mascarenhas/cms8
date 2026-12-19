<?php

namespace App\Http\Requests\Api;

use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitPresenceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && AssignableTeamUsers::playableTeamFor($user) !== null;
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
            'presence' => $this->isMethod('PATCH')
                ? ['required', 'string', 'in:office,mobile,away,meeting,unknown']
                : ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'teamId.required' => 'Select the active team.',
            'userId.required' => 'Select the current player.',
            'presence.required' => 'Choose your availability.',
            'presence.in' => 'Invalid availability.',
        ];
    }
}
