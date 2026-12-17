<?php

namespace App\Models;

use App\Enums\AppointmentKind;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Dossier extends Model
{
    protected $fillable = [
        'citizen_id',
        'receipt_number',
        'document_type',
        'reason',
        'is_student_priority',
        'birth_date',
        'birth_place',
        'address',
        'status',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'document_type'       => DocumentType::class,
            'reason'              => RequestReason::class,
            'is_student_priority' => 'boolean',
            'status'              => DossierStatus::class,
            'birth_date'          => 'date',
        ];
    }

    public function citizen(): BelongsTo
    {
        return $this->belongsTo(User::class, 'citizen_id');
    }

    // تسمية بديلة user حتى يعمل الإشعار المشترك في خدمات مثل DayClosureService
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'citizen_id');
    }

    /** موعد إيداع الملف (الموعد الأصلي الذي يُحجز مع الطلب) */
    public function appointment(): HasOne
    {
        return $this->hasOne(Appointment::class)->where('kind', AppointmentKind::Deposit->value);
    }

    /** موعد استلام الوثيقة بعد أن تصبح جاهزة */
    public function pickupAppointment(): HasOne
    {
        return $this->hasOne(Appointment::class)->where('kind', AppointmentKind::Pickup->value);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(DossierStatusLog::class);
    }

    /** عدد الأيام بعد الإيداع التي تصبح بعدها الوثيقة جاهزة تلقائيًا */
    public static function readyAfterDays(): int
    {
        return max(1, (int) config('appointments.ready_after_days', 15));
    }

    public function changeStatus(DossierStatus $to, ?User $actor, ?string $note = null): void
    {
        $from = $this->status;
        if ($from === $to) {
            return;
        }

        $this->update([
            'status'           => $to,
            'rejection_reason' => $to === DossierStatus::Rejected ? $note : $this->rejection_reason,
        ]);

        $this->logs()->create([
            'from_status' => $from->value,
            'to_status'   => $to->value,
            'changed_by'  => $actor?->id,
            'note'        => $note,
        ]);
    }
}
