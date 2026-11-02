<?php

namespace App\Enums;

enum ReviewStatus: string
{
    case Pending         = 'pending';
    case Approved        = 'approved';
    case NeedsCorrection = 'needs_correction';

    public function label(): string
    {
        return match ($this) {
            self::Pending         => 'بانتظار المراجعة',
            self::Approved        => 'مكتمل',
            self::NeedsCorrection => 'يحتاج تصحيحًا',
        };
    }
}

