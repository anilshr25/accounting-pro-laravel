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
        $isUpdate = in_array(strtolower($this->getMethod()), ['put', 'patch'], true);

        return [
            'employee_id' => $isUpdate
                ? 'sometimes|exists:employees,id'
                : 'required|exists:employees,id',
            'month' => 'sometimes|nullable|date_format:Y-m',
            'amount' => $isUpdate
                ? 'sometimes|numeric|gt:0'
                : 'required|numeric|gt:0',
            'advance_date' => $isUpdate
                ? 'sometimes|date'
                : 'nullable|date',
            'advance_miti' => 'sometimes|nullable|string|max:255',
            'payment_method' => 'sometimes|nullable|string|max:255',
            'reference' => 'sometimes|nullable|string|max:255',
            'remarks' => 'sometimes|nullable|string',
        ];
    }
}
