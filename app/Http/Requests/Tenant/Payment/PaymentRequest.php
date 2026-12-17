<?php

namespace App\Http\Requests\Tenant\Payment;

use Illuminate\Foundation\Http\FormRequest;

class PaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => 'required|in:customer,supplier',
            'party_id' => 'required|integer|min:1',
            'date' => 'required|date',
            'miti' => 'nullable|string|max:255',
            'amount' => 'required|numeric|decimal:0,2|gt:0|max:9999999999999.99',
            'payment_method' => 'required|string|max:255',
            'shift' => 'nullable|in:morning,evening',
            'transaction_id' => 'nullable|string|max:255',
            'remarks' => 'nullable|string',
        ];
    }
}
