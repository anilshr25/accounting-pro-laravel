<?php

namespace App\Http\Requests\Tenant\Invoice\Return;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InvoiceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'customer_id' => 'required|integer|exists:customers,id',
            'sales_return_number' => [
                'required',
                'string',
                'max:255',
                Rule::unique('invoice_returns', 'sales_return_number')->ignore($id),
            ],
            'return_date' => 'required|date',
            'return_miti' => 'required|string|max:255',
            'shift' => 'required|string|max:255',
            'tax' => 'nullable|numeric',
            'sub_total' => 'required|numeric',
            'total' => 'required|numeric',
            'type' => 'nullable|in:single,bulk',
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
