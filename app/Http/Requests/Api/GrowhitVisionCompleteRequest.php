<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionCompleteRequest extends FormRequest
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
            'followUp' => ['nullable', 'in:email,whatsapp'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'followUp.in' => 'El seguimiento tiene que ser por email o WhatsApp.',
        ];
    }
}
