<?php

namespace App\Support;

/** أرقام الهاتف الجزائرية: تُحفظ وتُقارن بصيغة واحدة 0XXXXXXXXX (جوال 05/06/07) */
final class Phone
{
    public const PATTERN = '/^0[5-7][0-9]{8}$/';

    /**
     * يقبل الصيغ الشائعة: 0550 12 34 56، 0550-123-456، ‎+213550123456، 00213550123456.
     * يعيد null إن لم يكن رقم جوال جزائريًا صالحًا.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', strtr($value, self::arabicDigits()));

        if (str_starts_with($digits, '00213')) {
            $digits = '0' . substr($digits, 5);
        } elseif (str_starts_with($digits, '213') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 3);
        }

        return preg_match(self::PATTERN, $digits) ? $digits : null;
    }

    /** @return array<string,string> */
    private static function arabicDigits(): array
    {
        return [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ];
    }
}
