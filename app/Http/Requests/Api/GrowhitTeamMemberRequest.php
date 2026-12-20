<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GrowhitTeamMemberRequest extends FormRequest
{
    public const ROLES = ['admin', 'developer', 'technical', 'editor', 'marketing', 'collaborator', 'employee'];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $removing = $this->routeIs('api.growhit-game.people.remove');

        return [
            'teamId' => ['required', 'integer:strict', 'min:1'],
            'userId' => ['required', 'integer:strict', 'min:1'],
            'memberId' => ['required', 'integer:strict', 'min:1'],
            'confirmed' => ['required', 'boolean:strict', 'accepted'],
            'role' => [$removing ? 'prohibited' : 'required', 'string', Rule::in(self::ROLES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => 'Confirmá el cambio del integrante.',
            'memberId.required' => 'Elegí una persona del equipo.',
            'role.required' => 'Elegí un rol del equipo.',
            'role.in' => 'Elegí un rol admitido.',
            'role.prohibited' => 'El rol no se usa al quitar a un integrante.',
        ];
    }
}
