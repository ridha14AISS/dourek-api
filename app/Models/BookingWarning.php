<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** إنذار على المواطن (إلغاء متأخر لموعد إيداع)؛ يُحتسب مع الغيابات في عقوبة الحجز */
class BookingWarning extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'reason', 'appointment_starts_at', 'document_type', 'receipt_number'];

    protected function casts(): array
    {
        return [
            'appointment_starts_at' => 'datetime',
            'created_at'            => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
