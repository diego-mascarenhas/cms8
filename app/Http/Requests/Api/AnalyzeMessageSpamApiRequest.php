<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class AnalyzeMessageSpamApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'mail_html' => ['sometimes', 'nullable', 'string', 'max:5000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.max' => __('El asunto es demasiado largo para analizarlo.'),
            'text.max' => __('El texto de vista previa es demasiado largo para analizarlo.'),
            'mail_html.max' => __('El contenido del correo es demasiado grande para analizarlo.'),
        ];
    }
}
