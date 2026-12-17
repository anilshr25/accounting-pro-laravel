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
            'payment_type' => 'required|in:cash,fonepay,cardpay',
            'remarks' => 'nullable|string|max:255',
            'shift' => 'required|in:morning,evening',
            'type' => 'nullable|in:single,bulk',
            'items' => $this->isMethod('post') ? 'required|array|min:1' : 'nullable|array',
            'items.*.product_id' => 'nullable|integer|min:1',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.rate' => 'required|numeric',
            'items.*.amount' => 'required|numeric',
        ];
    }
}
