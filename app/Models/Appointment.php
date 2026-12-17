<?php

namespace App\Models;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class Appointment extends Model
{
    protected $fillable = [
        'dossier_id',
        'kind',
        'time_slot_id',
        'status',
        'qr_token',
        'checked_in_at',
        'checked_in_by',
        'excused_at',
        'reminded_24h_at',
        'reminded_2h_at',
    ];

    protected $attributes = ['kind' => 'deposit'];

    protected function casts(): array
    {
        return [
            'kind'            => AppointmentKind::class,
            'status'          => AppointmentStatus::class,
            'checked_in_at'   => 'datetime',
            'excused_at'      => 'datetime',
            'reminded_24h_at' => 'datetime',
            'reminded_2h_at'  => 'datetime',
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

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function user(): HasOneThrough
    {
        return $this->hasOneThrough(
            User::class,
            Dossier::class,
            'id',         // dossiers.id
            'id',         // users.id
            'dossier_id', // appointments.dossier_id
            'citizen_id'  // dossiers.citizen_id
        );
    }

    public function isPickup(): bool
    {
        return $this->kind === AppointmentKind::Pickup;
    }

    public function startsAt(): Carbon
    {
        return $this->timeSlot->startsAt();
    }

    public function endsAt(): Carbon
    {
        return $this->timeSlot->endsAt();
    }
}
