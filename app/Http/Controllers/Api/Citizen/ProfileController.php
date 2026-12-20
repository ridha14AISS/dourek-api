<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Support\Algeria;
use App\Support\Phone;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * بيانات الحساب التي تُدخل مرة واحدة:
     * - تاريخ الميلاد: يُقفل بعد أول حجز، وبعدها يصحّحه العون فقط.
     * - الإقامة (ولاية + بلدية): قابلة للتعديل دائمًا، لأن المواطن قد ينتقل.
     * - رقم الهاتف: يُدخَل به إلى الحساب، لذلك هو فريد (الحسابات القديمة تضيفه من هنا).
     * يمكن إرسال أي جزء منها.
     */
    public function update(Request $request): UserResource
    {
        $user = $request->user();

        if ($request->has('email')) {
            $email = strtolower(trim((string) $request->input('email', '')));
            $request->merge(['email' => $email !== '' ? $email : null]);
        }

        if ($request->filled('phone')) {
            $request->merge(['phone' => Phone::normalize((string) $request->input('phone')) ?? $request->input('phone')]);
        }

        $data = $request->validate([
            'birth_date'  => ['sometimes', 'required', 'date', 'before:today', 'after:1900-01-01'],
            'wilaya_code' => ['sometimes', 'required', 'digits:2', 'between:1,58'],
            'commune_id'  => ['sometimes', 'required', 'integer'],
            'phone'       => ['sometimes', 'required', 'regex:' . Phone::PATTERN, Rule::unique('users', 'phone')->ignore($user->id)],
            // البريد اختياري: إرسال قيمة فارغة يحذفه (فتتوقف رسائل البريد)
            'email'       => ['sometimes', 'nullable', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [
            'phone.required'       => 'رقم الهاتف مطلوب.',
            'phone.regex'          => 'رقم الهاتف غير صالح (مثال: 0550123456).',
            'phone.unique'         => 'رقم الهاتف هذا مسجّل في حساب آخر.',
            'email.email'          => 'البريد الإلكتروني غير صالح (مثال: name@gmail.com).',
            'email.unique'         => 'هذا البريد مسجّل في حساب آخر.',
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'wilaya_code.*'        => 'اختر الولاية.',
            'commune_id.*'         => 'اختر البلدية.',
        ]);

        $changes = [];

        if (array_key_exists('birth_date', $data)) {
            if ($user->birthLocked()) {
                throw ValidationException::withMessages([
                    'birth_date' => ['تاريخ الميلاد مقفل بعد أول حجز. لتصحيحه راجع العون عند الشباك.'],
                ]);
            }
            $changes['birth_date'] = $data['birth_date'];
        }

        if (array_key_exists('wilaya_code', $data) || array_key_exists('commune_id', $data)) {
            $changes += self::residenceAttributes($data);
        }

        if (array_key_exists('phone', $data)) {
            $changes['phone'] = $data['phone'];
        }

        if (array_key_exists('email', $data)) {
            $changes['email'] = $data['email'];
        }

        if ($changes) {
            $user->update($changes);
        }

        return new UserResource($user->fresh());
    }

    /**
     * يتحقق أن البلدية تنتمي إلى الولاية ويشتق الأسماء من مرجع الخادم.
     *
     * @return array{wilaya_code:string, commune_id:int, wilaya_name:string, commune_name:string}
     */
    public static function residenceAttributes(array $data): array
    {
        $code = str_pad((string) ($data['wilaya_code'] ?? ''), 2, '0', STR_PAD_LEFT);
        $id   = (int) ($data['commune_id'] ?? 0);

        if (! Algeria::wilaya($code)) {
            throw ValidationException::withMessages(['wilaya_code' => ['الولاية غير معروفة.']]);
        }
        if (! Algeria::communeBelongsTo($id, $code)) {
            throw ValidationException::withMessages(['commune_id' => ['البلدية غير معروفة أو لا تنتمي إلى هذه الولاية.']]);
        }

        return [
            'wilaya_code'  => $code,
            'commune_id'   => $id,
            'wilaya_name'  => Algeria::wilaya($code)['ar'],
            'commune_name' => Algeria::commune($id)['ar'],
        ];
    }
}
