<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTeamMeetingRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('chat')))
        {
            $this->merge(['chat' => json_decode($this->input('chat'), true)]);
        }
    }

    public function rules(): array
    {
        $ref = $this->input('external_ref');
        $segment = is_string($ref) && str_starts_with($ref, 'colab:segment:');

        return [
            'title' => ['required', 'string', 'max:160'],
            'language' => ['nullable', 'string', 'size:2'],
            'external_ref' => ['nullable', 'string', 'max:160'],
            'participants' => ['nullable'],
            'audio' => [$segment ? 'required_without:chat' : 'required', 'file', 'mimes:mp3,wav,m4a,mp4,webm,weba,ogg,mpeg', 'max:512000'],
            'chat' => $segment ? ['sometimes', 'array', 'min:1', 'max:500'] : ['prohibited'],
            'chat.*' => ['array:author,text'],
            'chat.*.author' => ['required', 'string', 'regex:/^user:[0-9]+$/'],
            'chat.*.text' => ['required', 'string', 'max:4000'],
            'discard_audio_after_transcription' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Indicá un título para la reunión.',
            'audio.required' => 'Subí el audio de la reunión.',
            'audio.required_without' => 'El tema necesita audio o mensajes del chat.',
            'audio.mimes' => 'El audio tiene que ser mp3, wav, m4a, mp4, webm u ogg.',
            'audio.max' => 'El audio no puede pesar más de 500 MB.',
            'chat.array' => 'No se pudieron leer los mensajes del chat.',
            'chat.*.text.required' => 'Cada mensaje debe tener texto.',
        ];
    }
}
