<?php

namespace App\Http\Requests\Tenant\Salary;

use Illuminate\Foundation\Http\FormRequest;

class SalaryPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_date' => 'nullable|date',
            'payment_miti' => 'nullable|string|max:255',
        ];
    }
}
