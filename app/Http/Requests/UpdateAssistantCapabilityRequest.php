<?php

namespace App\Http\Requests;

use App\Enums\AssistantCapabilityRequestCategory;
use App\Enums\AssistantCapabilityRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssistantCapabilityRequest extends FormRequest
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
            'status' => ['required', Rule::in(AssistantCapabilityRequestStatus::values())],
            'category' => ['nullable', Rule::in(AssistantCapabilityRequestCategory::values())],
            'notes' => ['nullable', 'string', 'max:5000'],
            'external_url' => ['nullable', 'url', 'max:500'],
        ];
    }
}
