<?php

namespace App\Http\Requests\Tenant\Invoice;

use Illuminate\Foundation\Http\FormRequest;

class InvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_id' => 'nullable|integer',
            'invoice_miti' => 'required|string|max:255',
            'invoice_date' => 'required|date',
            'tax' => 'required|numeric',
            'sub_total' => 'required|numeric',
            'total' => 'required|numeric',
            'payment_type' => 'required|string|max:255',
            'remarks' => 'nullable|string|max:255',
            'shift' => 'required|string|max:255',
            'type' => 'nullable|in:single,bulk',
            'items' => $this->isMethod('post') ? 'required|array|min:1' : 'nullable|array',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|numeric',
            'items.*.rate' => 'required|numeric',
            'items.*.amount' => 'required|numeric',
        ];
    }
}
