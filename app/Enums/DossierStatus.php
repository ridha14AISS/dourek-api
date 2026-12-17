<?php

namespace App\Enums;

enum DossierStatus: string
{
    case Waiting    = 'waiting';     // قيد الانتظار
    case Received   = 'received';    // تم الاستقبال
    case Processing = 'processing';  // قيد الإنجاز
    case Ready      = 'ready';       // جاهز للاستلام
    case Delivered  = 'delivered';   // تم التسليم (استلمها المواطن في موعد الاستلام)
    case Rejected   = 'rejected';    // مرفوض
    case Absent     = 'absent';      // غائب
    case Cancelled  = 'cancelled';   // ملغى

    public function label(): string
    {
        return match ($this) {
            self::Waiting    => 'قيد الانتظار',
            self::Received   => 'تم الاستقبال',
            self::Processing => 'قيد الإنجاز',
            self::Ready      => 'جاهز للاستلام',
            self::Delivered  => 'تم التسليم',
            self::Rejected   => 'مرفوض',
            self::Absent     => 'غائب',
            self::Cancelled  => 'ملغى',
        };
    }

    /** الحالات النشطة التي تمنع حجزًا ثانيًا لنفس الوثيقة (RG02) */
    public function isActive(): bool
    {
        return in_array($this, [self::Waiting, self::Received, self::Processing], true);
    }

    public static function activeValues(): array
    {
        return [self::Waiting->value, self::Received->value, self::Processing->value];
    }

    /** الانتقالات التي يستطيع العون تنفيذها يدويًا */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Received   => [self::Processing, self::Rejected],
            self::Processing => [self::Ready, self::Rejected],
            default          => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedNext(), true);
    }
}
