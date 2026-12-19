<?php

namespace App\Http\Requests;

use App\Services\WeeklyWorkPlanService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStrategyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->currentTeam !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $rules = [
            'strategy' => ['required', 'array'],
        ];

        foreach (app(WeeklyWorkPlanService::class)->allowedStrategyFieldKeys() as $key)
        {
            $rules['strategy.'.$key] = ['sometimes', 'nullable', 'string', 'max:5000'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'strategy.required' => 'Enviá las notas de estrategia.',
            'strategy.array' => 'Las notas de estrategia tienen que ser un listado.',
        ];
    }
}
