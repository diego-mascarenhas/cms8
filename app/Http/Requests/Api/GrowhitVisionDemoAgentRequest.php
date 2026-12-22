<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\Api\Concerns\ValidatesGrowhitVisionTurn;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitVisionDemoAgentRequest extends FormRequest
{
    use ValidatesGrowhitVisionTurn;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->visionTurnRules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->visionTurnMessages();
    }
}
