<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GrowhitDepartmentRequest extends FormRequest
{
    public const ICONS = ['building', 'briefcase', 'chart', 'megaphone', 'code', 'wallet', 'clipboard', 'users', 'headset', 'package', 'settings'];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name')))
        {
            $this->merge(['name' => Str::squish($this->input('name'))]);
        }
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $toggle = $this->has('enabled');
        $details = $toggle ? 'prohibited' : 'required';

        return [
            'teamId' => ['required', 'integer:strict', 'min:1'],
            'userId' => ['required', 'integer:strict', 'min:1'],
            'confirmed' => ['required', 'boolean:strict', 'accepted'],
            'departmentId' => [$toggle ? 'required' : 'nullable', 'integer:strict', 'min:1'],
            'enabled' => ['sometimes', 'boolean:strict'],
            'name' => [$details, 'string', 'max:80', 'regex:/[^\p{C}\s]/u', 'not_regex:/\p{Cc}/u'],
            'color' => [$details, 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'icon' => [$details, 'string', Rule::in(self::ICONS)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => 'Confirm the department change.',
            'departmentId.required' => 'Choose an existing department.',
            'enabled.boolean' => 'Choose whether to enable the department.',
            'name.required' => 'Enter a department name.',
            'color.regex' => 'Choose a six-digit hex color.',
            'icon.in' => 'Choose a supported department icon.',
        ];
    }
}
