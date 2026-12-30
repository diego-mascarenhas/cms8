<?php

namespace App\Http\Requests\Api;

use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;

class ImportEnterprisesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $team = $this->attributes->get('team');
        $sourceProvider = $this->attributes->get('source_provider');

        return $team instanceof Team && is_string($sourceProvider) && $sourceProvider !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = (int) config('import.batch_size', 100);

        return [
            'records' => ['required', 'array', 'min:1', 'max:'.$max],
            'records.*' => ['required', 'array'],
        ];
    }
}
