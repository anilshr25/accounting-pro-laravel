<?php

namespace App\Http\Requests\Tenant\SubGroup;

use Illuminate\Foundation\Http\FormRequest;

class SubGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'group_id' => 'required|integer|exists:groups,id',
        ];
    }
}
