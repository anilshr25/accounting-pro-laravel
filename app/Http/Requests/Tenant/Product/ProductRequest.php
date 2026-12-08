<?php

namespace App\Http\Requests\Tenant\Product;

use Illuminate\Foundation\Http\FormRequest;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_name' => 'required|string|max:255',
            'unit' => 'nullable|string|max:255',
            'sell_price' => 'nullable|numeric',
            'cost_price' => 'nullable|numeric',
            'is_vat_included' => 'nullable|boolean',
            'category' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:255',
            'sub_group_id' => 'nullable|integer|exists:sub_groups,id',
            'quantity' => 'nullable|numeric|min:0',
        ];
    }
}
