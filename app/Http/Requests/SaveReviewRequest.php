<?php

namespace App\Http\Requests;

use App\Models\ReviewItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveReviewRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('use-reviews') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'responsible_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'shared' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', Rule::in(array_keys(ReviewItem::PRIORITIES))],
            'status' => $this->isMethod('post') ? ['prohibited'] : ['sometimes', Rule::in(array_keys(ReviewItem::STATUSES))],
            'note' => ['nullable', 'string', 'max:2000'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'remind_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    public function messages(): array
    {
        return [
            'responsible_id.*' => 'Elegí un responsable válido.',
            'shared.boolean' => 'Elegí la visibilidad de la revisión.',
            'priority.in' => 'Elegí una prioridad válida.',
            'status.*' => 'Elegí un estado válido.',
            'note.max' => 'El motivo admite hasta 2000 caracteres.',
            'comment.max' => 'El comentario admite hasta 2000 caracteres.',
            'remind_at.*' => 'Elegí una fecha y hora futuras para el recordatorio.',
        ];
    }
}
