<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GrowhitCreditRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $team = $user?->currentTeam;

        return $team && $user->belongsToTeam($team)
            && (! $this->isMethod('POST') || $user->canManageTeam($team));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'credits' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', Rule::in(config('services.stripe.growhit_credits.packs'))],
        ];
    }

    protected function passedValidation(): void
    {
        abort_unless($this->integer('teamId') === (int) $this->user()->currentTeam->id
            && $this->integer('userId') === (int) $this->user()->id, 409);
    }

    public function messages(): array
    {
        return ['credits.in' => __('Choose an available credit pack.')];
    }
}
