<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSubscriptionClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAccessBilling() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $teamId = $this->user()?->currentTeam?->id;
        $enterpriseRule = Rule::exists('enterprises', 'id')
            ->where(fn ($query) => $query->whereNull('deleted_at')->when(
                $teamId !== null,
                fn ($query) => $query->where('team_id', $teamId),
            ));

        return [
            'enterprise_id' => ['nullable', 'integer', $enterpriseRule],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'enterprise_id.exists' => 'El cliente seleccionado no es válido para tu equipo.',
        ];
    }
}
