<?php

namespace App\Http\Requests\Api;

use Closure;

trait ValidatesMessageSubjects
{
    /** @return array<string, array<mixed>> */
    private function subjectRules(bool $creating): array
    {
        $subject = ['string', 'min:3', 'max:50', 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}<>]/u'];

        return [
            'name' => [$creating || $this->has('subject_alternatives') ? 'required' : 'sometimes', 'filled', ...$subject],
            'subject_rotation' => ['required_with:subject_alternatives', 'boolean'],
            'subject_alternatives' => ['present_with:subject_rotation', 'array', 'list', $this->boolean('subject_rotation') ? 'min:1' : 'min:0', 'max:4'],
            'subject_alternatives.*' => [
                'bail', 'required', ...$subject, 'distinct:ignore_case',
                function (string $attribute, string $value, Closure $fail): void
                {
                    $name = $this->input('name');
                    if (is_string($name) && mb_strtolower($value) === mb_strtolower($name))
                    {
                        $fail(__('La variante debe ser distinta del asunto principal.'));
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.not_regex' => __('El asunto debe ser texto simple en una sola línea.'),
            'subject_alternatives.min' => __('Agregá una variante para activar la rotación.'),
            'subject_alternatives.max' => __('Podés agregar hasta cuatro variantes.'),
            'subject_alternatives.*.distinct' => __('Los asuntos deben ser distintos.'),
            'subject_alternatives.*.not_regex' => __('Cada variante debe ser texto simple en una sola línea.'),
            'subject_alternatives.*.min' => __('Cada variante debe tener entre 3 y 50 caracteres.'),
            'subject_alternatives.*.max' => __('Cada variante debe tener entre 3 y 50 caracteres.'),
        ];
    }
}
