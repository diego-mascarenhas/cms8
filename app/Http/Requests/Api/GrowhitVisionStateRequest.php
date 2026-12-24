<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionStateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'sentiment' => $this->filled('sentiment') ? trim((string) $this->input('sentiment')) : null,
            'intent' => $this->filled('intent') ? trim((string) $this->input('intent')) : null,
            'notes' => $this->filled('notes') ? trim((string) $this->input('notes')) : null,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'uuid'],
            'sentiment' => ['required', 'string', 'max:40'],
            'intent' => ['required', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:280'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'sessionId.uuid' => 'La sesión de visión no es válida.',
            'sentiment.required' => 'Falta el estado emocional.',
            'intent.required' => 'Falta la intención.',
            'notes.max' => 'Las notas del estado son demasiado largas.',
        ];
    }
}
