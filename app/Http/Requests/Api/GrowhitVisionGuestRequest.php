<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Api\Concerns\ValidatesGrowhitVisionJpeg;
use App\Support\SpokenEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionGuestRequest extends FormRequest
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
            'surname' => $this->filled('surname') ? trim((string) $this->input('surname')) : null,
            'email' => SpokenEmail::normalize($this->filled('email') ? (string) $this->input('email') : null),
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
            'name' => ['required', 'string', 'max:120'],
            'surname' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            ...$this->visionJpegRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sessionId.required' => 'Falta la sesión de visión.',
            'name.required' => 'Falta el nombre de la otra persona.',
            'surname.required' => 'Falta el apellido de la otra persona.',
            'email.required' => 'Falta el email de la otra persona.',
            'email.email' => 'El email no es válido.',
            ...$this->visionJpegMessages(),
        ];
    }
}
