<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    protected $fillable = [
        'dossier_id', 'time_slot_id', 'status', 'qr_token',
        'checked_in_at', 'checked_in_by',
    ];

    protected function casts(): array
    {
        return [
            'status'        => AppointmentStatus::class,
            'checked_in_at' => 'datetime',
        ];
    }

    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(TimeSlot::class);
    }
}