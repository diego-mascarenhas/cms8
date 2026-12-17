<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class GrowhitAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public const HASH_RULES = ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'];

    public function rules(): array
    {
        if ($this->routeIs('game.verify'))
        {
            return ['hash' => self::HASH_RULES];
        }

        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'game_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Ingresá tu correo.',
            'email.email' => 'Ingresá un correo válido.',
            'hash.regex' => 'Solicitá un nuevo enlace.',
            'game_url.url' => 'La URL del juego no es válida.',
        ];
    }
}
