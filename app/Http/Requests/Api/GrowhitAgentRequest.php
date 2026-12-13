<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitAgentRequest extends FormRequest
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
        $write = $this->isMethod('POST') ? 'required' : 'prohibited';

        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'action' => [$write, 'string', 'in:start,answer,cancel'],
            'confirmed' => [$this->isMethod('POST') ? 'accepted' : 'prohibited'],
            'departmentId' => [$write, 'integer', 'min:1'],
            'version' => [$write, 'integer', 'min:0'],
            'peerId' => [$this->input('action') === 'start' ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'text' => [in_array($this->input('action'), ['start', 'answer'], true) ? 'required' : 'prohibited', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => 'Confirm the agent request.',
            'text.required' => 'Write the assignment or your answer.',
            'departmentId.required' => 'Choose a department.',
        ];
    }
}
