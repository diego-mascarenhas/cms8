<?php

namespace App\Http\Requests\Api;

use App\Support\AssignableTeamUsers;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitCafeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && AssignableTeamUsers::playableTeamFor($user) !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $action = $this->input('action');
        $editing = in_array($action, ['create', 'edit'], true);

        return [
            'teamId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'action' => $this->isMethod('GET') ? ['prohibited'] : ['required', 'in:create,edit,archive,reopen,message'],
            'topicId' => [$this->isMethod('GET') ? 'sometimes' : ($action === 'create' ? 'prohibited' : 'required'), 'integer', 'min:1'],
            'version' => [$this->isMethod('POST') && $action !== 'create' ? 'required' : 'prohibited', 'integer', 'min:1'],
            'name' => [$editing ? 'required' : 'prohibited', 'string', 'max:48'],
            'description' => [$editing ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:160'],
            'text' => [$action === 'message' ? 'required' : 'prohibited', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Choose a topic name.',
            'topicId.required' => 'Select a topic.',
            'version.required' => 'Reload the topic.',
            'text.required' => 'Enter a message.',
        ];
    }
}
