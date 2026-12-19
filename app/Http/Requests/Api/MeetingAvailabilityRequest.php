<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class MeetingAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isJson();
    }

    public function validationData(): array
    {
        return $this->json()->all();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'invitation' => ['bail', 'required', 'string', 'max:2048', 'regex:/^[a-zA-Z0-9_-]+={0,2}$/D'],
            'slots' => ['sometimes', 'array', 'max:12'],
            'slots.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['invitation.*' => 'La invitación no es válida.'];
    }
}
