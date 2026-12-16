<?php

namespace App\Http\Requests\Tenant\Daybook;

use Illuminate\Foundation\Http\FormRequest;

class DaybookIndexRequest extends FormRequest
{
    public function rules(): array
    {
        // Cheques and daybook entries have no shift column. Never mix full-day rows with partial totals.
        return [
            'date' => ['required', 'date'],
            'shift' => ['nullable', 'in:all'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
