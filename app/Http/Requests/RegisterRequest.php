<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nin'        => ['required', 'digits:18', 'unique:users,nin'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'phone'      => ['nullable', 'regex:/^0[5-7][0-9]{8}$/'],
            'password'   => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'nin.digits'  => 'رقم التعريف الوطني يجب أن يتكون من 18 رقمًا.',
            'nin.unique'  => 'هذا الرقم مسجّل مسبقًا.',
            'phone.regex' => 'رقم الهاتف غير صالح.',
        ];
    }
}