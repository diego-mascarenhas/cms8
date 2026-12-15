<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePublicMeetingCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->attributes->get('meetingReport')?->allow_comments;
    }

    protected function getRedirectUrl(): string
    {
        return route('meeting-report.public', $this->route('token')).'#continuacion';
    }

    public function rules(): array
    {
        return [
            'author' => ['bail', 'required', 'string', 'max:100', 'not_regex:/\x00/'],
            'text' => ['bail', 'required', 'string', 'max:2000', 'not_regex:/\x00/'],
        ];
    }

    public function messages(): array
    {
        return [
            'author.required' => 'Indica tu nombre.',
            'author.string' => 'El nombre no es válido.',
            'author.not_regex' => 'El nombre no es válido.',
            'author.max' => 'El nombre admite hasta 100 caracteres.',
            'text.required' => 'Escribe un mensaje.',
            'text.string' => 'El mensaje no es válido.',
            'text.not_regex' => 'El mensaje no es válido.',
            'text.max' => 'El mensaje admite hasta 2000 caracteres.',
        ];
    }
}
