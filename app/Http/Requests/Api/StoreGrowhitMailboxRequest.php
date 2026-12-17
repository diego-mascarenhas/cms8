<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class StoreGrowhitMailboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('signature')))
        {
            $this->merge(['signature' => trim($this->input('signature'))]);
        }

        foreach (['name', 'host', 'username', 'folder'] as $field)
        {
            if (is_string($this->input($field)))
            {
                $this->merge([$field => Str::squish($this->input($field))]);
            }
        }

        $this->merge([
            'encryption' => $this->input('encryption') ?: 'ssl',
            'protocol' => $this->input('protocol') ?: 'imap',
            'folder' => $this->input('folder') ?: 'INBOX',
            'port' => $this->input('port') ?: 993,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmed' => ['required', 'accepted'],
            'name' => ['required', 'string', 'max:255'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', 'string', 'in:ssl,tls,none'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'protocol' => ['required', 'string', 'in:imap,imap2'],
            'folder' => ['required', 'string', 'max:255'],
            'signature' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Ingresá el nombre de la casilla.',
            'host.required' => 'Ingresá el servidor IMAP.',
            'port.required' => 'Ingresá el puerto.',
            'username.required' => 'Ingresá el usuario de la casilla.',
            'password.required' => 'Ingresá la contraseña de la casilla.',
        ];
    }
}
