<?php

namespace App\Http\Requests;

use App\Models\Contact;
use Illuminate\Foundation\Http\FormRequest;

class UpdateContactVisionAssistantRequest extends FormRequest
{
    public function authorize(): bool
    {
        $contact = Contact::query()->find($this->route('id'));

        return $contact !== null && ($this->user()?->can('update', $contact) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt_key' => ['nullable', 'string', 'max:255'],
            'funnel_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'funnel_id.integer' => 'El embudo de visión no es válido.',
        ];
    }
}
