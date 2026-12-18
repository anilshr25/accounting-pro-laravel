<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class AssignBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'access_version' => [$this->isMethod('put') ? 'required' : 'sometimes', 'string', 'size:64'],
            'tenant_id' => [
                'required',
                'string',
                'exists:central.tenants,id',
            ],

            'role_id' => [
                'required',
                'integer',
                'exists:central.roles,id',
            ],

            'is_active' => [
                'nullable',
                'boolean',
            ],
        ];
    }
}
