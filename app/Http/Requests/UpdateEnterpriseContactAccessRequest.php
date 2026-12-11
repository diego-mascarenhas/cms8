<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEnterpriseContactAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['nullable', 'string', 'min:8'],
            'send_access' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void
        {
            $password = trim((string) $this->input('password', ''));
            $sendAccess = (bool) $this->boolean('send_access');

            if ($password === '' && ! $sendAccess)
            {
                $validator->errors()->add('password', 'Indicá una contraseña o marcá enviar acceso.');
            }
        });
    }
}
