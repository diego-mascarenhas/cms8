<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EnterpriseUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.date' => 'La fecha de inicio del período no es válida.',
            'from.required_with' => 'Indicá el inicio y el fin del período.',
            'to.date' => 'La fecha de fin del período no es válida.',
            'to.required_with' => 'Indicá el inicio y el fin del período.',
            'to.after_or_equal' => 'El fin del período tiene que ser posterior o igual al inicio.',
        ];
    }
}
