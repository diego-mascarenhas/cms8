<?php

namespace App\Http\Requests\Api;

use App\Models\Order;
use App\Services\SupplierPriceListImportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class BriefOrderFromDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Order::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:15360'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => __('Choose a document to read.'),
            'file.file' => __('Choose a document to read.'),
            'file.max' => __('The file may not be greater than 15 MB.'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void
        {
            $file = $this->file('file');
            if ($file === null)
            {
                return;
            }

            $extension = strtolower($file->getClientOriginalExtension());
            if (! in_array($extension, SupplierPriceListImportService::FILE_EXTENSIONS, true))
            {
                $validator->errors()->add('file', __('The file must be a CSV, spreadsheet, PDF, or image.'));
            }
        });
    }
}
