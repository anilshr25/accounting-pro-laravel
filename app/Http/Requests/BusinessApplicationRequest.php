<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BusinessApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user('owner')?->is_active;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:10'],
            'address' => ['nullable', 'string', 'max:255'],
            'pan_no' => ['nullable', 'string', 'max:50'],
            'tenant_id' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
