<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveGrowhitSimulationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->currentTeam && $user->canManageTeam($user->currentTeam);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        abort_if(strlen($this->getContent()) > 2_000_000, 413);

        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:0'],
            'company' => ['required', 'array:areas,positions,people,clients,projects,tasks,finance,simulation,agenda,cafe,packing'],
            'company.packing' => ['sometimes', 'array', 'list', 'size:3'],
            'company.packing.*' => ['required', 'in:processing,packing,ready,dispatched,delivered'],
            'company.cafe' => ['sometimes', 'array', 'list', 'max:30'],
            'company.cafe.*' => ['array:id,version,name,description,archived,messages'],
            'company.cafe.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'company.cafe.*.version' => ['required', 'integer', 'min:1'],
            'company.cafe.*.name' => ['required', 'string', 'max:48', 'distinct:ignore_case'],
            'company.cafe.*.description' => ['present', 'nullable', 'string', 'max:160'],
            'company.cafe.*.archived' => ['required', 'boolean'],
            'company.cafe.*.messages' => ['present', 'array', 'list', 'max:50'],
            'company.cafe.*.messages.*' => ['array:author,senderId,text,at'],
            'company.cafe.*.messages.*.author' => ['required', 'string', 'max:255'],
            'company.cafe.*.messages.*.senderId' => ['required', 'integer', 'min:0'],
            'company.cafe.*.messages.*.text' => ['required', 'string', 'max:500'],
            'company.cafe.*.messages.*.at' => ['required', 'date'],
            'company.areas' => ['required', 'array', 'list', 'max:500'],
            'company.positions' => ['present', 'array', 'list', 'max:3000'],
            'company.people' => ['present', 'array', 'list', 'max:2000'],
            'company.people.*.presence' => ['sometimes', 'in:office,mobile,away'],
            'company.agenda' => ['sometimes', 'array', 'list', 'max:100'],
            'company.agenda.*' => ['array:title,start,end,members,guests'],
            'company.agenda.*.title' => ['required', 'string', 'max:100'],
            'company.agenda.*.start' => ['required', 'integer', 'between:540,1019'],
            'company.agenda.*.end' => ['required', 'integer', 'between:541,1020', 'gt:company.agenda.*.start'],
            'company.agenda.*.members' => ['required', 'array', 'list', 'max:2000'],
            'company.agenda.*.guests' => ['present', 'array', 'list', 'max:10'],
            'company.agenda.*.guests.*' => ['string', 'max:100'],
            'company.clients' => ['present', 'array', 'list', 'max:10000'],
            'company.projects' => ['sometimes', 'array', 'list'],
            'company.tasks' => ['sometimes', 'array', 'list'],
            'company.finance' => ['sometimes', 'array:currency,cash,income,expense,capturedAt'],
            'company.simulation' => ['sometimes', 'array'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void
        {
            if ($validator->errors()->isNotEmpty())
            {
                return;
            }

            $game = $this->input('company');
            foreach ($game['agenda'] ?? [] as $meeting)
            {
                foreach ($meeting['members'] as $index)
                {
                    if (! is_int($index) || ! isset($game['people'][$index]))
                    {
                        $validator->errors()->add('company.agenda', __('La reunión tiene participantes inválidos.'));

                        return;
                    }
                }
            }
            $links = [
                'areas' => [],
                'people' => [],
                'positions' => ['area' => 'areas', 'person' => 'people'],
                'clients' => ['owner' => 'people'],
                'projects' => ['owner' => 'people', 'client' => 'clients'],
                'tasks' => ['owner' => 'people', 'project' => 'projects'],
            ];

            foreach ($links as $section => $references)
            {
                foreach ($game[$section] ?? [] as $rowIndex => $row)
                {
                    if (! is_string($row['name'] ?? null) || trim($row['name']) === '')
                    {
                        $validator->errors()->add('company.'.$section, __('Hay una fila sin nombre.'));

                        return;
                    }

                    if ($section === 'areas' && array_key_exists('icon', $row) && ! in_array($row['icon'], GrowhitDepartmentRequest::ICONS, true))
                    {
                        $validator->errors()->add("company.areas.{$rowIndex}.icon", 'Choose a supported department icon.');

                        return;
                    }

                    if ($section === 'people' && array_key_exists('avatar', $row))
                    {
                        $validator->errors()->add("company.people.{$rowIndex}.avatar", 'Save avatars separately from the simulation.');

                        return;
                    }

                    foreach ($references as $field => $target)
                    {
                        $index = $row[$field] ?? null;
                        if (array_key_exists($field, $row) && $index === null && in_array($field, ['owner', 'client', 'person'], true))
                        {
                            continue;
                        }

                        if (! is_int($index) || ! isset($game[$target][$index]))
                        {
                            $validator->errors()->add('company.'.$section, __('La partida tiene referencias inválidas.'));

                            return;
                        }
                    }
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'company.required' => __('Faltan los datos de la partida.'),
            'company.array' => __('El formato de la partida no es válido.'),
            'revision.required' => __('Volvé a cargar la partida antes de guardar.'),
        ];
    }
}
