<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Api\Concerns\ValidatesGrowhitVisionJpeg;
use App\Support\SpokenEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionIdentifyRequest extends FormRequest
{
    use ValidatesGrowhitVisionJpeg;

    public function authorize(): bool
    {
        return true;
    }

    protected function dropInvalidVisionJpeg(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => $this->filled('name') ? trim((string) $this->input('name')) : null,
            'email' => SpokenEmail::normalize($this->filled('email') ? (string) $this->input('email') : null),
            'phone' => $this->filled('phone') ? trim((string) $this->input('phone')) : null,
        ]);
        $this->prepareJpegForValidation();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:30'],
            ...$this->visionJpegRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'email.email' => 'El email no es válido.',
            ...$this->visionJpegMessages(),
        ];
    }
}
