<?php

namespace App\Http\Requests\Api;

use App\Models\ImportCredential;
use Illuminate\Foundation\Http\FormRequest;

class ImportEnterprisesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('import_credential') instanceof ImportCredential;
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
