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
            'birth_date'  => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'birth_place' => ['required', 'string', 'max:100'],
            'wilaya_code' => ['required', 'digits:2', 'between:1,58'],
            'commune_id'  => ['required', 'integer'],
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
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'birth_place.required' => 'مكان الميلاد مطلوب.',
            'wilaya_code.*'        => 'اختر الولاية.',
            'commune_id.*'         => 'اختر البلدية.',
        ];
    }
}