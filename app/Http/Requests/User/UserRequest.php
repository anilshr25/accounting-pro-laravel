<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $existing = $this->isMethod('post') && $this->boolean('existing');
        $batch = $this->isMethod('post') && $this->has('memberships');

        return [
            'existing' => ['sometimes', 'boolean'],
            'name' => [$existing ? 'nullable' : 'required', 'string', 'max:255'],
            'email' => [
                $this->isMethod('post') ? 'required' : 'sometimes',
                'email', 'max:255',
                ...($existing ? [] : [Rule::unique('central.users', 'email')->ignore($this->route('id'))]),
            ],
            'password' => [$existing || ! $this->isMethod('post') ? 'prohibited' : 'required', 'string', 'min:8'],
            'tenant_id' => [$batch ? 'prohibited' : 'required', 'string', 'max:255'],
            'access_version' => ['sometimes', 'string', 'size:64'],
            'expected_role' => ['sometimes', 'string', 'max:255'],
            'role' => [$batch ? 'prohibited' : 'required', 'string', 'max:255'],
            'memberships' => [$batch ? 'required' : 'prohibited', 'array', 'min:1', 'max:100'],
            'memberships.*.tenant_id' => ['required', 'string', 'distinct', 'max:255'],
            'memberships.*.role' => ['required', 'string', 'max:255'],
            'permission_ids' => [$batch ? 'prohibited' : 'sometimes', 'array'],
            'permission_ids.*' => ['integer', 'exists:central.permissions,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'A user with this email already exists.',
            'tenant_id.exists' => 'The selected business does not exist.',
        ];
    }
}
