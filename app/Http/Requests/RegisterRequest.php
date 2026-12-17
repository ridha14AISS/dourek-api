<?php

namespace App\Http\Requests;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * إنشاء حساب المواطن برقم الهاتف: الاسم واللقب والهاتف وكلمة المرور فقط.
 * تاريخ الميلاد ومكان الإقامة يُطلبان لاحقًا من الحساب، قبل أول حجز.
 */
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
            'first_name' => ['required', 'string', 'max:100'],
            'last_name'  => ['required', 'string', 'max:100'],
            'phone'      => ['required', 'regex:' . Phone::PATTERN, 'unique:users,phone'],
            'password'   => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.required' => 'رقم الهاتف مطلوب، وستدخل به إلى حسابك.',
            'phone.regex'    => 'رقم الهاتف غير صالح (مثال: 0550123456).',
            'phone.unique'   => 'رقم الهاتف هذا مسجّل في حساب آخر.',
        ];
    }
}
