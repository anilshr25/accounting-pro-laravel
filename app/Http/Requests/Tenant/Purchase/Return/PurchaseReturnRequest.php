<?php

namespace App\Http\Requests\Tenant\Purchase\Return;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_return_number' => [
                'required',
                'string',
                'max:255',
                Rule::unique('purchase_returns', 'purchase_return_number')->ignore($id),
            ],
            'return_date' => 'required|date',
            'return_miti' => 'required|string|max:255',
            'tax' => 'nullable|numeric',
            'sub_total' => 'required|numeric',
            'total' => 'required|numeric',
            'status' => 'nullable|string|max:255',
            'returned_by' => 'required|string|max:255',
            'remarks' => 'nullable|string',
            'items' => $this->isMethod('post') ? 'required|array|min:1' : 'nullable|array',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|numeric',
            'items.*.rate' => 'required|numeric',
            'items.*.amount' => 'required|numeric',
        ];
    }
}
