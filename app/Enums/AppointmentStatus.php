<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Booked    = 'booked';
    case Attended  = 'attended';
    case Cancelled = 'cancelled';
    case Missed    = 'missed';

    public function label(): string
    {
        return match ($this) {
            self::Booked    => 'محجوز',
            self::Attended  => 'تم الحضور',
            self::Cancelled => 'ملغى',
            self::Missed    => 'فائت',
        };
    }

    /** الحالات التي تشغل مكانًا في الفترة */
    public static function occupyingValues(): array
    {
        return [self::Booked->value, self::Attended->value];
    }
}