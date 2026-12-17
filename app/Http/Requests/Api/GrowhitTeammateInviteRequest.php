<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitTeammateInviteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'departmentId' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'hours' => ['required', 'numeric', 'min:0.01', 'max:40', 'decimal:0,2'],
            'game_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => 'Confirmá la invitación.',
            'email.required' => 'Ingresá el correo de quien querés sumar.',
            'email.email' => 'Ingresá un correo válido.',
            'title.required' => 'Indicá el nombre del puesto.',
            'departmentId.required' => 'Elegí un área.',
            'hours.required' => 'Indicá las horas semanales.',
            'game_url.url' => 'La URL del juego no es válida.',
        ];
    }
}
