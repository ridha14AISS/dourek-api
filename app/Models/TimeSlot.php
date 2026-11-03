<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TimeSlot extends Model
{
    /** تتحول الأماكن غير المحجوزة من حصة التلاميذ إلى عادية قبل الموعد بهذه المدة (48 ساعة) */
    public const PRIORITY_RELEASE_HOURS = 48;

    protected $fillable = ['slot_date', 'start_time', 'end_time', 'capacity', 'priority_capacity'];

    protected function casts(): array
    {
        return [
            'slot_date'         => 'date',
            'starts_at'         => 'datetime',
            'ends_at'           => 'datetime',
            'capacity'          => 'integer',
            'priority_capacity' => 'integer',
        ];
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function waitlistEntries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class);
    }

    public function startsAt(): Carbon
    {
        return $this->starts_at instanceof Carbon
            ? $this->starts_at
            : Carbon::parse($this->slot_date->toDateString() . ' ' . $this->start_time);
    }

    public function endsAt(): Carbon
    {
        return $this->ends_at instanceof Carbon
            ? $this->ends_at
            : Carbon::parse($this->slot_date->toDateString() . ' ' . $this->end_time);
    }

    /** هل أُفرجت حصة التلاميذ للجميع (قبل الموعد بأقل من 48 ساعة)؟ */
    public function isPriorityReleased(): bool
    {
        return $this->startsAt()->lt(now()->addHours(self::PRIORITY_RELEASE_HOURS));
    }

    /** أماكن الحصة التي لم يحجزها تلاميذ بعد (محجوزة لهم ما دامت الحصة غير مُفرَج عنها) */
    public function reservedUnused(int $studentBooked): int
    {
        if ($this->isPriorityReleased()) {
            return 0;
        }

        return max(0, min($this->priority_capacity, $this->capacity) - $studentBooked);
    }

    /** الأماكن المتاحة لهذا الطالب: التلميذ يرى كل الفراغات، والعادي يرى ما عدا المحجوز للتلاميذ */
    public function remainingFor(int $booked, int $studentBooked, bool $student): int
    {
        $free = $this->capacity - $booked;

        if (! $student) {
            $free -= $this->reservedUnused($studentBooked);
        }

        return max(0, $free);
    }

    public function occupiedCount(): int
    {
        return $this->appointments()
            ->whereIn('status', AppointmentStatus::occupyingValues())
            ->count();
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query
            ->whereDate('slot_date', '>=', now()->addDay()->toDateString())
            ->whereNotIn('slot_date', ClosedDay::select('closed_date'))
            ->whereRaw(
                'capacity > (select count(*) from appointments
                             where appointments.time_slot_id = time_slots.id
                             and appointments.status in (?, ?))',
                AppointmentStatus::occupyingValues()
            );
    }
}
