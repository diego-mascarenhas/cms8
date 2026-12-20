<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitAssignmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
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
        $action = $this->input('action');
        $creating = in_array($action, ['position', 'task'], true);
        $moving = $action === 'move';

        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
            'action' => ['required', 'string', 'in:position,replace,move,task,reassign'],
            'responsibleId' => [$moving ? 'prohibited' : 'required', 'integer', 'min:1'],
            'previousId' => [$creating ? 'prohibited' : ($moving ? 'nullable' : 'required'), 'integer', 'min:1'],
            'recordId' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'title' => [$creating ? 'required' : 'prohibited', 'string', 'max:255'],
            'departmentId' => [in_array($action, ['position', 'move'], true) ? 'required' : 'prohibited', 'integer', 'min:1'],
            'hours' => [$creating ? 'required' : 'prohibited', 'numeric', 'min:0.01', $action === 'position' ? 'max:40' : 'max:10000', 'decimal:0,2'],
            'projectId' => [$action === 'task' ? 'nullable' : 'prohibited', 'integer', 'min:1'],
            'due' => [$action === 'task' ? 'required' : 'prohibited', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmed.accepted' => 'Confirm the assignment.',
            'responsibleId.required' => 'Choose a team member.',
            'title.required' => 'Enter a title.',
            'due.after_or_equal' => 'Choose today or a later date.',
        ];
    }
}
