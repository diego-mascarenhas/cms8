<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UnlockPublicMeetingReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('meetingReport');
    }

    protected function getRedirectUrl(): string
    {
        return route('meeting-report.public', $this->route('token'));
    }

    public function rules(): array
    {
        return [
            'password' => ['bail', 'required', 'string', 'regex:/\A[^\x00]{1,72}\z/'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.required' => 'Introduce la contraseña del informe.',
            'password.string' => 'La contraseña no es válida.',
            'password.regex' => 'La contraseña no es válida.',
        ];
    }
}
