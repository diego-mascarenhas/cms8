<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GameEmailReplyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:1000'],
            'to' => ['prohibited'],
            'cc' => ['prohibited'],
            'bcc' => ['prohibited'],
            'subject' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'message.required' => __('Escribí una respuesta.'),
            'message.max' => __('La respuesta no puede superar los 1000 caracteres.'),
        ];
    }
}
