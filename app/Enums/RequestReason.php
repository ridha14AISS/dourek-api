<?php

namespace App\Enums;

enum RequestReason: string
{
    case FirstTime = 'first_time';
    case Renewal   = 'renewal';
    case Loss      = 'loss';

    public function label(): string
    {
        return match ($this) {
            self::FirstTime => 'لأول مرة',
            self::Renewal   => 'تجديد',
            self::Loss      => 'ضياع',
        };
    }
}