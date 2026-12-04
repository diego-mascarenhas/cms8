<?php

namespace App\Http\Requests\Api;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreProductNameAliasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Product::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', 'string', 'max:255'],
            'product_id' => ['required', 'integer'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void
        {
            if ($validator->errors()->isNotEmpty())
            {
                return;
            }

            $product = Product::query()->whereKey($this->integer('product_id'))->exists();
            if (! $product)
            {
                $validator->errors()->add('product_id', __('The selected product is invalid.'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source.required' => __('The name is required.'),
            'product_id.required' => __('The product is required.'),
        ];
    }
}
