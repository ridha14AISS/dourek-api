<?php

namespace App\Enums;

/** نوع الموعد: إيداع الملف (الموعد الأصلي) أو استلام الوثيقة الجاهزة */
enum AppointmentKind: string
{
    case Deposit = 'deposit';
    case Pickup  = 'pickup';

    public function label(): string
    {
        return match ($this) {
            self::Deposit => 'إيداع الملف',
            self::Pickup  => 'استلام الوثيقة',
        };
    }
}
