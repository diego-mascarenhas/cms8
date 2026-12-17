<?php

namespace App\Http\Requests\Api;

use App\Support\SpamRegistrationName;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $name = ['bail', 'required', 'string', 'max:100', static function (string $attribute, mixed $value, Closure $fail): void
        {
            if (SpamRegistrationName::isRandomToken($value))
            {
                $fail('Escribí tu nombre y apellido reales.');
            }
        }];

        return [
            'firstName' => $name,
            'lastName' => $name,
            'position' => ['required', 'string', 'max:100'],
            'hash' => GrowhitAccessRequest::HASH_RULES,
            'email' => ['prohibited'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
        ] + GrowhitAvatarRequest::avatarRules(required: true);
    }

    public function messages(): array
    {
        return [
            'hash.required' => 'Validá tu correo antes de crear la cuenta.',
            'firstName.required' => 'Ingresá tu nombre.',
            'lastName.required' => 'Ingresá tu apellido.',
            'position.required' => 'Ingresá tu puesto.',
            'avatar.required' => 'Configurá tu avatar.',
            'password.min' => 'Elegí una contraseña de al menos 8 caracteres.',
        ];
    }
}
