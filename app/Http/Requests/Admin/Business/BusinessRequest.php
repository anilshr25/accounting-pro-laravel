<?php

namespace App\Http\Requests\Admin\Business;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['slug' => Str::slug($this->input('name'))]);
        }
    }

    public function rules(): array
    {
        $businessId = $this->route('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required',
                'string',
                'max:255',
                Rule::unique('central.businesses', 'slug')->ignore($businessId),
                Rule::unique('central.business_applications', 'reserved_slug'),
            ],
            'email' => ['required', 'email', 'max:255', Rule::unique('central.businesses', 'email')->ignore($businessId), Rule::unique('central.business_applications', 'reserved_email')],
            'phone' => ['nullable', 'string', 'max:10'],
            'pan_no' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:255'],
            'status' => [
                'nullable',
                Rule::in(['active', 'inactive', 'pending']),
            ],

            'tenant_id' => ['missing'],
            'tenant' => [$businessId ? 'exclude' : 'missing'],
            'domain' => ['missing'],
            'existing_tenant' => ['missing'],
            'tenancy_db_name' => ['missing'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Business name is required.',
            'email.email' => 'Please provide a valid email address.',
            'email.unique' => 'That email is already registered or reserved.',
            'slug.unique' => 'That business name is already registered or reserved.',
            'tenant_id.missing' => 'Use accounting:link-legacy to link an existing tenant.',
        ];
    }
}
