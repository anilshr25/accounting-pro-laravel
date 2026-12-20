<?php

namespace App\Http\Requests\Tenant\Salary;

use Illuminate\Foundation\Http\FormRequest;

class SalaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = in_array(strtolower($this->getMethod()), ['put', 'patch'], true);

        return [
            'employee_id' => $isUpdate
                ? 'sometimes|nullable|exists:employees,id'
                : 'nullable|exists:employees,id',
            'month' => [
                $isUpdate ? 'sometimes' : 'required',
                'date_format:Y-m',
            ],
            'amount' => $isUpdate
                ? 'sometimes|numeric|min:0'
                : 'required|numeric|min:0',
            'bonus_amount' => 'nullable|numeric|min:0',
            'deduction_amount' => 'nullable|numeric|min:0',
            'payment_date' => 'nullable|date',
            'payment_miti' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,partial,paid',
        ];
    }
}
