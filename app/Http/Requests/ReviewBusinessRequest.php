<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReviewBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user('admin')?->is_active;
    }

    public function rules(): array
    {
        return ['reason' => [$this->route('decision') === 'reject' ? 'required' : 'prohibited', 'string', 'max:500']];
    }
}
