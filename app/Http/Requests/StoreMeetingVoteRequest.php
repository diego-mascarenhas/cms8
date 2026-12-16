<?php

namespace App\Http\Requests;

use App\Models\MeetingVote;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMeetingVoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && $this->attributes->get('meetingReport')?->allow_votes;
    }

    protected function getRedirectUrl(): string
    {
        return route('meeting-report.public', $this->route('token')).'#votacion';
    }

    public function rules(): array
    {
        return [
            'target' => ['bail', 'required', 'string', Rule::in(array_keys($this->attributes->get('meetingReport')->feedbackTargets()))],
            'vote' => ['bail', 'required', 'string', Rule::in(array_keys(MeetingVote::OPTIONS))],
        ];
    }

    public function messages(): array
    {
        return [
            'target.*' => 'Elegí un tema o punto vigente de esta reunión.',
            'vote.*' => 'Elegí una opción de voto válida.',
        ];
    }
}
