<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SharedWhatsAppReplyRequest extends FormRequest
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
            'message' => ['required', 'string', 'max:4096'],
            'client_message_id' => ['nullable', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'message.required' => __('Escribí una respuesta.'),
            'message.max' => __('La respuesta admite hasta 4096 caracteres.'),
        ];
    }
}
