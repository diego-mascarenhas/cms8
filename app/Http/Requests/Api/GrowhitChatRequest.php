<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->belongsToTeam($user->currentTeam)
            && ! $user->actsAsClientOnTeam($user->currentTeam);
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
            'peerId' => [$this->isMethod('GET') ? 'sometimes' : 'required', 'integer', 'min:1'],
            'text' => $this->isMethod('POST') ? ['required', 'string', 'max:1000'] : ['prohibited'],
            'through' => $this->isMethod('PATCH') ? ['required', 'integer', 'min:1'] : ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'peerId.required' => 'Select a player.',
            'text.required' => 'Enter a message.',
            'text.max' => 'Messages cannot exceed 1000 characters.',
            'through.required' => 'Specify the last visible message.',
        ];
    }
}
