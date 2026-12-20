<?php

namespace App\Http\Requests\Tenant\Salary;

use Illuminate\Foundation\Http\FormRequest;

class SalaryAdvanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'employee_id' => 'required|exists:employees,id',
            'amount' => 'required|numeric|gt:0',
            'advance_date' => 'nullable|date',
            'advance_miti' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:255',
            'remarks' => 'nullable|string',
        ];
    }
}
