<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Support\Algeria;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * بيانات الحساب التي تُدخل مرة واحدة:
     * - الميلاد: يُقفل بعد أول حجز، وبعدها يصحّحه العون فقط.
     * - الإقامة (ولاية + بلدية): قابلة للتعديل دائمًا، لأن المواطن قد ينتقل.
     * يمكن إرسال أحد الجزأين أو كليهما.
     */
    public function update(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'birth_date'  => ['sometimes', 'required', 'date', 'before:today', 'after:1900-01-01'],
            'birth_place' => ['sometimes', 'required', 'string', 'max:100'],
            'wilaya_code' => ['sometimes', 'required', 'digits:2', 'between:1,58'],
            'commune_id'  => ['sometimes', 'required', 'integer'],
        ], [
            'birth_date.required'  => 'تاريخ الميلاد مطلوب.',
            'birth_date.before'    => 'تاريخ الميلاد يجب أن يكون قبل اليوم.',
            'birth_date.after'     => 'تاريخ الميلاد يجب أن يكون بعد 1900.',
            'birth_place.required' => 'مكان الميلاد مطلوب.',
            'wilaya_code.*'        => 'اختر الولاية.',
            'commune_id.*'         => 'اختر البلدية.',
        ]);

        $changes = [];

        if (array_key_exists('birth_date', $data) || array_key_exists('birth_place', $data)) {
            if ($user->birthLocked()) {
                throw ValidationException::withMessages([
                    'birth_date' => ['بيانات الميلاد مقفلة بعد أول حجز. لتصحيحها راجع العون عند الشباك.'],
                ]);
            }
            if (! isset($data['birth_date'], $data['birth_place'])) {
                throw ValidationException::withMessages(['birth_date' => ['أدخل تاريخ الميلاد ومكانه معًا.']]);
            }
            $changes['birth_date']  = $data['birth_date'];
            $changes['birth_place'] = trim($data['birth_place']);
        }

        if (array_key_exists('wilaya_code', $data) || array_key_exists('commune_id', $data)) {
            $changes += self::residenceAttributes($data);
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
