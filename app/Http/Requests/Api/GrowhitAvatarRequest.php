<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class GrowhitAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->current_team_id !== null;
    }

    /** Validate the original sprite strings before middleware trimming or empty-string conversion. */
    public function validationData(): array
    {
        if ($this->isMethod('GET'))
        {
            return $this->query();
        }

        $body = $this->isJson() ? json_decode($this->getContent(), true) : null;

        return is_array($body) ? $body : [];
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $id = ['required', $this->isMethod('GET') ? 'integer' : 'integer:strict', 'min:1'];
        $scope = ['teamId' => $id, 'userId' => $id];
        if ($this->isMethod('GET'))
        {
            return $scope;
        }

        return $scope + self::avatarRules();
    }

    public static function avatarRules(bool $required = false): array
    {
        $color = ['required_unless:avatar,null', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];

        return [
            'avatar' => ['present', $required ? 'required' : 'nullable', 'array:pixels,hair,shirt,style,accessory'],
            'avatar.hair' => $color,
            'avatar.shirt' => $color,
            'avatar.style' => ['required_unless:avatar,null', 'string', 'in:original,short,long,bun,bald'],
            'avatar.accessory' => ['required_unless:avatar,null', 'string', 'in:none,glasses,cap,headphones'],
            'avatar.pixels' => ['sometimes', 'required', 'string', 'regex:/\A[0-9a-fA-F]{1536}\z/'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void
        {
            $allowed = $this->isMethod('GET') ? ['teamId', 'userId'] : ['teamId', 'userId', 'avatar'];
            if (array_diff(array_keys($this->all()), $allowed) || ($this->isMethod('PUT') && $this->query()))
            {
                $validator->errors()->add('request', 'Unexpected avatar request fields.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'teamId.required' => 'Select the active team.',
            'userId.required' => 'Select the current player.',
            'avatar.present' => 'Provide an avatar or null to reset it.',
            'avatar.array' => 'Provide only the supported avatar fields.',
            'avatar.pixels.regex' => 'Provide exactly 1536 hexadecimal characters.',
            'avatar.hair.regex' => 'Choose a six-digit hex hair color.',
            'avatar.shirt.regex' => 'Choose a six-digit hex shirt color.',
        ];
    }
}
