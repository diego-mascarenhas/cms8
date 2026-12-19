<?php

namespace App\Http\Requests;

use App\Models\ContactWeeklyAvailability;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateContactWeeklyAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'monday' => ['required', 'boolean'],
            'tuesday' => ['required', 'boolean'],
            'wednesday' => ['required', 'boolean'],
            'thursday' => ['required', 'boolean'],
            'friday' => ['required', 'boolean'],
            'saturday' => ['required', 'boolean'],
            'sunday' => ['required', 'boolean'],
            'slots' => ['nullable', 'array', 'max:42'],
            'slots.*.weekday' => ['required', 'string', 'in:'.implode(',', ContactWeeklyAvailability::WEEKDAYS)],
            'slots.*.start_time' => ['required', 'date_format:H:i'],
            'slots.*.end_time' => ['required', 'date_format:H:i'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void
        {
            $slots = $this->input('slots');
            if (! is_array($slots))
            {
                return;
            }

            $byDay = [];
            foreach ($slots as $index => $slot)
            {
                if (! is_array($slot))
                {
                    continue;
                }
                $start = (string) ($slot['start_time'] ?? '');
                $end = (string) ($slot['end_time'] ?? '');
                $weekday = (string) ($slot['weekday'] ?? '');
                if ($start === '' || $end === '' || $end <= $start)
                {
                    $validator->errors()->add('slots.'.$index.'.end_time', 'La hora de fin tiene que ser posterior a la de inicio.');

                    continue;
                }
                foreach ($byDay[$weekday] ?? [] as $existing)
                {
                    if ($start < $existing['end_time'] && $existing['start_time'] < $end)
                    {
                        $validator->errors()->add('slots.'.$index.'.start_time', 'Las franjas del mismo día no pueden superponerse.');
                    }
                }
                $byDay[$weekday][] = ['start_time' => $start, 'end_time' => $end];
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slots.*.start_time.date_format' => 'Elegí una hora de inicio válida.',
            'slots.*.end_time.date_format' => 'Elegí una hora de fin válida.',
            'slots.*.weekday.in' => 'Elegí un día de la semana válido.',
        ];
    }
}
