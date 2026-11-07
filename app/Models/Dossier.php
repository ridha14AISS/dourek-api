<?php

namespace App\Models;

use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\ReviewStatus;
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
        'review_status', 'review_note', 'correction_note', 'reviewed_at', 'reviewed_by',
    ];

    protected $attributes = ['review_status' => 'pending'];

    protected function casts(): array
    {
        return [
            'document_type'       => DocumentType::class,
            'reason'              => RequestReason::class,
            'is_student_priority' => 'boolean',
            'status'              => DossierStatus::class,
            'birth_date'          => 'date',
            'review_status'       => ReviewStatus::class,
            'reviewed_at'         => 'datetime',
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

    public function documents(): HasMany
    {
        return $this->hasMany(DossierDocument::class);
    }

    public function appointment(): HasOne
    {
        return $this->hasOne(Appointment::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(DossierStatusLog::class);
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
