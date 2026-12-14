<?php

namespace App\Http\Requests\Api;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

class GrowhitWarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $model = $this->routeIs('api.growhit-game.stock') ? Product::class : Order::class;

        return $this->user()?->can('viewAny', $model) ?? false;
    }

    public function rules(): array
    {
        if ($this->isMethod('POST'))
        {
            return [
                'confirmed' => ['required', 'accepted'],
                'revision' => ['required', 'string', 'size:64'],
                'next' => ['required', 'in:packing,ready,dispatched,delivered'],
                'checked' => ['required_if:next,ready', 'array'],
                'checked.*' => ['integer', 'min:0', 'distinct'],
            ];
        }

        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'search' => ['nullable', 'string', 'max:120'],
            'brand' => ['nullable', 'integer', 'min:0'],
            'category' => ['nullable', 'integer', 'min:0'],
            'filter' => ['nullable', 'in:active,processing,shipping,delivered'],
        ];
    }

    public function messages(): array
    {
        return [
            'checked.required_if' => __('Check the items before marking the order as ready.'),
            'next.in' => __('Invalid delivery stage.'),
            'confirmed.accepted' => __('Confirm the order update.'),
        ];
    }
}
