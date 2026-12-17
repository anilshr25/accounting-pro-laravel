<?php

namespace App\Http\Requests\Tenant\Cheque;

use Illuminate\Foundation\Http\FormRequest;

class ChequeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_account_id' => 'nullable|integer',
            'type' => 'required|in:customer,supplier',
            'cheque_number' => 'required|string|max:255',
            'party_id' => 'required|integer',
            'amount' => 'required|numeric|decimal:0,2|gt:0',
            'date' => 'required|date',
            'miti' => 'required|string|max:255',
            'remarks' => 'nullable|string|max:255',
            'status' => 'required|in:pending,cleared,cancelled',
            'bank_name' => 'nullable|string|max:255',
        ];
    }
}
