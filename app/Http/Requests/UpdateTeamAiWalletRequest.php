<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTeamAiWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canSeeCrossTeamUsageBilling() ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', 'in:prepaid,postpaid'],
            'bonus' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'monthly_free' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reference' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'mode.*' => 'Selecciona prepago o pospago.',
            'bonus.*' => 'Introduce entre 1 y 2.147.483.647 créditos enteros o deja el campo vacío.',
            'monthly_free.*' => 'Introduce el mínimo mensual en créditos enteros (0 para desactivarlo).',
            'reference.*' => 'Referencia no válida. Vuelve a enviar el formulario.',
        ];
    }
}
