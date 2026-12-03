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
            'rate' => 'required|numeric',
            'is_vat_included' => 'nullable|boolean',
            'category' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:255',
            'quantity' => 'nullable|numeric|min:0',
        ];
    }
}
