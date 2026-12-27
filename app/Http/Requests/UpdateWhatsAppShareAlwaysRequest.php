<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWhatsAppShareAlwaysRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'always' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'always.required' => __('Indicate whether the shared line stays visible without Ausente.'),
            'always.boolean' => __('Indicate whether the shared line stays visible without Ausente.'),
        ];
    }
}
