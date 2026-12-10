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
            'product_unit_id' => 'nullable|integer|exists:product_units,id',
            'sell_price' => 'nullable|numeric',
            'cost_price' => 'nullable|numeric',
            'is_vat_included' => 'nullable|boolean',
            'vat_percentage' => 'nullable|numeric|min:0|max:100',
            'category' => 'nullable|string|max:255',
            'product_category_id' => 'nullable|integer|exists:product_categories,id',
            'type' => 'nullable|string|max:255',
            'product_type_id' => 'nullable|integer|exists:product_types,id',
            'sub_group_id' => 'nullable|integer|exists:sub_groups,id',
            'quantity' => 'nullable|numeric|min:0',
        ];
    }
}
