<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GrowhitMailerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    protected function prepareForValidation(): void
    {
        foreach (['url', 'goal', 'cta', 'audience', 'offer', 'benefits', 'urgency', 'avoid'] as $field)
        {
            if (is_string($this->input($field)))
            {
                $this->merge([$field => Str::squish($this->input($field))]);
            }
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $creating = $this->input('source') === 'create';

        return [
            'confirmed' => ['required', 'accepted'],
            'source' => ['required', 'string', Rule::in(['create', 'import'])],
            'url' => [$creating ? 'prohibited' : 'required', 'string', 'max:2000'],
            'goal_type' => [$creating ? 'required' : 'prohibited', 'string', Rule::in([
                'newsletter', 'launch', 'promo', 'reactivate', 'event', 'onboarding', 'other',
            ])],
            'goal' => [$creating ? 'required' : 'prohibited', 'string', 'min:10', 'max:2000'],
            'cta' => [$creating ? 'required' : 'prohibited', 'string', 'min:3', 'max:255'],
            'audience' => [$creating ? 'required' : 'prohibited', 'string', 'min:10', 'max:2000'],
            'offer' => [$creating ? 'required' : 'prohibited', 'string', 'min:10', 'max:2000'],
            'benefits' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:2000'],
            'urgency' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:500'],
            'avoid' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:1000'],
            'tone' => [$creating ? 'required' : 'prohibited', 'string', Rule::in([
                'close', 'professional', 'urgent', 'educational',
            ])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => __('Confirmá el newsletter.'),
            'source.in' => __('Elegí si vas a preparar uno nuevo o a pegar una URL.'),
            'url.required' => __('Pegá la URL o el número de un newsletter de Mailer.'),
            'goal.required' => __('Contá qué tienen que lograr con este envío.'),
            'goal.min' => __('El objetivo tiene que tener al menos 10 caracteres.'),
            'cta.required' => __('Decí qué tiene que hacer el lector.'),
            'audience.required' => __('Contá a quién le hablamos.'),
            'audience.min' => __('La audiencia tiene que tener al menos 10 caracteres.'),
            'offer.required' => __('Contá la novedad o la oferta.'),
            'offer.min' => __('La propuesta tiene que tener al menos 10 caracteres.'),
            'tone.required' => __('Elegí el tono del correo.'),
        ];
    }
}
