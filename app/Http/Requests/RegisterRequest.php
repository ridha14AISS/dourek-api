<?php

namespace App\Http\Requests;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** الرقم يُوحَّد قبل التحقق حتى لا يُسجَّل الرقم نفسه بصيغتين */
    protected function prepareForValidation(): void
    {
        if ($this->filled('phone')) {
            $this->merge(['phone' => Phone::normalize((string) $this->input('phone')) ?? $this->input('phone')]);
        }
    }

    public function rules(): array
    {
        return [
            'nin'        => ['required', 'digits:18', 'unique:users,nin'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'birth_date'  => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'wilaya_code' => ['required', 'digits:2', 'between:1,58'],
            'commune_id'  => ['required', 'integer'],
            'phone'      => ['required', 'regex:' . Phone::PATTERN, 'unique:users,phone'],
            'password'   => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'nin.digits'  => 'رقم التعريف الوطني يجب أن يتكون من 18 رقمًا.',
            'nin.unique'  => 'هذا الرقم مسجّل مسبقًا.',
            'phone.required' => 'رقم الهاتف مطلوب، وستدخل به إلى حسابك.',
            'phone.regex'    => 'رقم الهاتف غير صالح (مثال: 0550123456).',
            'phone.unique'   => 'رقم الهاتف هذا مسجّل في حساب آخر.',
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'wilaya_code.*'        => 'اختر الولاية.',
            'commune_id.*'         => 'اختر البلدية.',
        ];
    }
}