<?php

namespace App\Models;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\UserRole;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasPushSubscriptions, Notifiable;

    protected $fillable = [
        'first_name', 'last_name', 'birth_date', 'birth_place', 'birth_locked_at',
        'wilaya_code', 'commune_id', 'wilaya_name', 'commune_name',
        'email', 'phone', 'password', 'is_active',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password'        => 'hashed',
            'role'            => UserRole::class,
            'is_active'       => 'boolean',
            'birth_date'      => 'date',
            'birth_locked_at' => 'datetime',
        ];
    }

    public function dossiers(): HasMany
    {
        return $this->hasMany(Dossier::class, 'citizen_id');
    }

    /** هل اكتملت بيانات الميلاد على الحساب؟ */
    public function hasBirthData(): bool
    {
        return $this->birth_date !== null;
    }

    /** بعد أول حجز تُقفل بيانات الميلاد ولا يغيّرها إلا العون */
    public function birthLocked(): bool
    {
        return $this->birth_locked_at !== null;
    }

    /** هل اختار المواطن ولايته وبلديته؟ (تحلّ محل كتابة العنوان في كل حجز) */
    public function hasResidence(): bool
    {
        return $this->commune_id !== null && filled($this->commune_name) && filled($this->wilaya_name);
    }

    public function appointments(): HasManyThrough
    {
        return $this->hasManyThrough(
            Appointment::class,
            Dossier::class,
            'citizen_id', // dossiers.citizen_id
            'dossier_id', // appointments.dossier_id
            'id',         // users.id
            'id'          // dossiers.id
        );
    }

    public function waitlistEntries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class);
    }

    /**
     * يتحقق مما إذا كان المواطن محظورًا مؤقتًا من الحجز بسبب تكرار الغياب غير المعذور.
     * تُحتسب مواعيد الإيداع فقط: فوات موعد الاستلام لا يُعاقَب عليه (الوثيقة تبقى بانتظاره).
     */
    public function bookingBlockedUntil(): ?Carbon
    {
        $cfg = config('appointments.penalty', [
            'max_absences'  => 3,
            'window_months' => 6,
            'block_days'    => 14,
        ]);

        $missed = $this->appointments()
            ->select('appointments.*')
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->where('appointments.kind', AppointmentKind::Deposit->value)
            ->where('appointments.status', AppointmentStatus::Missed->value)
            ->whereNull('appointments.excused_at')
            ->where('time_slots.ends_at', '>=', now()->subMonths((int) $cfg['window_months']))
            ->orderByDesc('time_slots.ends_at')
            ->limit((int) $cfg['max_absences'])
            ->with('timeSlot')
            ->get();

        if ($missed->count() < (int) $cfg['max_absences']) {
            return null;
        }

        $latestEndsAt = $missed->first()->endsAt();
        $until        = $latestEndsAt->copy()->addDays((int) $cfg['block_days']);

        return $until->isFuture() ? $until : null;
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }
}
