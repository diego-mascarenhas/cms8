<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGrowhitLandingLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if (filled($this->input('leave_blank')))
        {
            return [
                'leave_blank' => ['nullable', 'string', 'max:255'],
            ];
        }

        $call = $this->input('intent') === 'call';

        return [
            'intent' => ['required', 'string', Rule::in(['demo', 'call'])],
            'leave_blank' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'surname' => [$call ? 'nullable' : 'required', 'string', 'min:2', 'max:80'],
            'email' => [$call ? 'nullable' : 'required', 'email:rfc', 'max:120'],
            'phone' => [
                $call ? 'required' : 'nullable',
                'string',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail) use ($call): void
                {
                    $digits = preg_replace('/\D/', '', (string) $value) ?? '';

                    if ($digits === '' && ! $call)
                    {
                        return;
                    }

                    if (strlen($digits) < 8 || strlen($digits) > 15)
                    {
                        $fail('Revisá el teléfono (con código de país).');
                    }
                },
            ],
            'business' => [$call ? 'nullable' : 'required', 'string', 'min:2', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Decinos tu nombre.',
            'name.min' => 'Decinos tu nombre.',
            'surname.required' => 'Decinos tu apellido.',
            'surname.min' => 'Decinos tu apellido.',
            'email.required' => 'El email no es válido.',
            'email.email' => 'El email no es válido.',
            'phone.required' => 'Revisá el teléfono (con código de país).',
            'business.required' => '¿Cómo se llama el negocio?',
            'business.min' => '¿Cómo se llama el negocio?',
        ];
    }
}
