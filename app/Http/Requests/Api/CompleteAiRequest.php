<?php

namespace App\Http\Requests\Api;

use App\Services\AiCompletionService;
use App\Support\AiTasks;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CompleteAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->currentTeam !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'module' => ['required', 'string', Rule::in(AiCompletionService::ALLOWED_MODULES)],
            'prompt' => ['required', 'string', 'min:1', 'max:100000'],
            'max_tokens' => ['nullable', 'integer', 'min:1', 'max:16000'],
            'temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'service' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            // Older clients still send this. Compression is decided here and the value is ignored.
            'toon' => ['nullable', 'array'],
            'toon.used_toon' => ['nullable', 'boolean'],
            'toon.json_size' => ['nullable', 'integer', 'min:0'],
            'toon.toon_size' => ['nullable', 'integer', 'min:0'],
            'toon.json_tokens' => ['nullable', 'integer', 'min:0'],
            'toon.toon_tokens' => ['nullable', 'integer', 'min:0'],
            'toon.tokens_saved' => ['nullable', 'integer', 'min:0'],
            'toon.savings_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'module.required' => __('Indicá el módulo de IA.'),
            'module.in' => __('El módulo de IA no es válido.'),
            'prompt.required' => __('El prompt es obligatorio.'),
            'model.max' => __('El modelo de IA no es válido.'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void
            {
                $model = $this->input('model');
                if (! is_string($model) || trim($model) === '')
                {
                    return;
                }

                if (! AiTasks::isAllowedCompletionModel($model))
                {
                    $validator->errors()->add('model', __('El modelo de IA no es válido.'));
                }
            },
        ];
    }
}
