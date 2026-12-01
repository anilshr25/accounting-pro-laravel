<?php

namespace App\Http\Requests\Tenant\Salary;

use Illuminate\Foundation\Http\FormRequest;

class SalaryAdvanceAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'advance_id' => 'required|exists:salary_advances,id',
            'salary_id' => 'required|exists:salaries,id',
            'amount' => 'required|numeric|gt:0',
        ];
    }
}
