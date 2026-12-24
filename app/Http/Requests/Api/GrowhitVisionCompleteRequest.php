<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Api\Concerns\ValidatesGrowhitVisionJpeg;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionCompleteRequest extends FormRequest
{
    use ValidatesGrowhitVisionJpeg;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareJpegForValidation();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'uuid'],
            'followUp' => ['nullable', 'in:email,whatsapp'],
            ...$this->visionJpegRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'followUp.in' => 'El seguimiento tiene que ser por email o WhatsApp.',
            ...$this->visionJpegMessages(),
        ];
    }
}
