<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'login'    => ['required', 'string'], // للمواطن: رقم التعريف أو رقم الهاتف. للعون والمدير: البريد
            'password' => ['required', 'string'],
        ];
    }
}