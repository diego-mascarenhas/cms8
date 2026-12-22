<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'uuid'],
            'turnId' => ['required', 'string', 'max:80'],
            'audioSeconds' => ['required', 'integer', 'min:1', 'max:120'],
            'promptTokens' => ['sometimes', 'integer', 'min:0', 'max:200000'],
            'completionTokens' => ['sometimes', 'integer', 'min:0', 'max:200000'],
            'model' => ['sometimes', 'nullable', 'string', 'max:80'],
            'heard' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'text' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'turnId.required' => 'Falta el turno de visión.',
            'audioSeconds.required' => 'Falta la duración del audio.',
        ];
    }
}
