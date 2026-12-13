<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateGrowhitTaskStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'previousStatusId' => ['required', 'integer', 'min:1'],
            'statusId' => ['required', 'integer', 'exists:task_statuses,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'previousStatusId.required' => __('Actualizá las tareas antes de cambiar el estado.'),
            'statusId.exists' => __('El estado seleccionado no está disponible.'),
            'statusId.required' => __('Elegí un estado.'),
        ];
    }
}
