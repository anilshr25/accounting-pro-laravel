<?php

namespace App\Http\Requests\Auth;

final class AdminLoginRequest extends LoginRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
