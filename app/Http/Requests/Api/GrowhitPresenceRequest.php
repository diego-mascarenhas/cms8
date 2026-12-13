<?php

namespace App\Http\Requests\Api;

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

        return $user && $user->currentTeam && ($user->canManageTeam($user->currentTeam)
            || ($this->isMethod('PATCH') && $user->belongsToTeam($user->currentTeam) && ! $user->actsAsClientOnTeam($user->currentTeam)));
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
                ? ['required', 'string', 'in:office,mobile,away,unknown']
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
