<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class GrowhitInvoiceImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'teamId' => ['required', 'integer'],
            'userId' => ['required', 'integer'],
            'departmentId' => ['nullable', 'integer'],
            'confirmed' => ['accepted'],
            'files' => ['required', 'array', 'min:1', 'max:40'],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'files.required' => 'Soltá al menos una factura en PDF o imagen.',
            'files.max' => 'Podés importar hasta 40 facturas por lote.',
            'files.*.mimes' => 'Solo PDF, JPG, PNG o WEBP.',
            'files.*.max' => 'Cada archivo puede pesar hasta 10 MB.',
        ];
    }
}
