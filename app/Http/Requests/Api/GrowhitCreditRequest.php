<?php

namespace App\Http\Requests\Api;

use App\Services\Billing\GrowhitAiCreditCheckout;
use App\Support\PasswordResetFrontendUrl;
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'credits' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', Rule::in(array_keys(GrowhitAiCreditCheckout::packs()))],
            'frontend_url' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'string', 'max:255', Rule::in(PasswordResetFrontendUrl::allowed())],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('frontend_url'))
        {
            $this->merge([
                'frontend_url' => rtrim((string) $this->input('frontend_url'), '/'),
            ]);
        }
    }

    protected function passedValidation(): void
    {
        abort_unless($this->integer('teamId') === (int) $this->user()->currentTeam->id
            && $this->integer('userId') === (int) $this->user()->id, 409);
    }

    public function messages(): array
    {
        return [
            'credits.in' => __('Choose an available credit pack.'),
            'frontend_url.in' => __('The return URL is not allowed.'),
        ];
    }
}
