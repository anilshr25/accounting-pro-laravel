<?php

namespace App\Http\Requests\Tenant\Employee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['is_customer', 'create_customer'] as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);

            if (is_string($value)) {
                $normalized = strtolower(trim($value));

                if (in_array($normalized, ['true', 'false'], true)) {
                    $this->merge([$field => $normalized === 'true']);
                }
            }
        }
    }

    public function rules(): array
    {
        $employeeId = $this->route('id');

        return [
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('employees', 'email')
                    ->ignore($employeeId, 'id'),
            ],
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'designation' => 'nullable|string|max:255',
            'department' => 'nullable|string|max:255',
            'joining_date' => 'nullable|date',
            'pan_no' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('employees', 'pan_no')
                    ->ignore($employeeId, 'id'),
            ],
            'license_no' => 'nullable|string|max:255',
            'salary' => 'nullable|numeric|min:0',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,inactive',
            'is_customer' => 'nullable|boolean',
            'create_customer' => 'nullable|boolean',
        ];
    }
}
