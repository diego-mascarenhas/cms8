<?php

namespace App\Http\Requests;

use App\Enums\AssistantCapabilityRequestCategory;
use App\Enums\AssistantCapabilityRequestSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAssistantCapabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->hasAnyRole(['admin', 'root']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_message' => ['required', 'string', 'max:5000'],
            'assistant_reply_excerpt' => ['nullable', 'string', 'max:1000'],
            'category' => ['nullable', Rule::in(AssistantCapabilityRequestCategory::values())],
            'notes' => ['nullable', 'string', 'max:5000'],
            'external_url' => ['nullable', 'url', 'max:500'],
            'source' => ['nullable', Rule::in(AssistantCapabilityRequestSource::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_message.required' => __('La consulta del usuario es obligatoria.'),
        ];
    }
}
