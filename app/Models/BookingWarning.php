<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * إنذار على المواطن يبقى بعد حذف ملفه: إلغاء متأخر لموعد إيداع، أو غياب حُذف ملفه.
 * الغياب المعذور يُسجَّل للإحصائيات فقط ولا يُحتسب إنذارًا.
 */
class BookingWarning extends Model
{
    public const UPDATED_AT = null;

    public const LATE_CANCELLATION = 'late_cancellation';
    public const ABSENCE = 'absence';
    public const EXCUSED_ABSENCE = 'excused_absence';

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
