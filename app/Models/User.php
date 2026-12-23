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

    public function bookingWarnings(): HasMany
    {
        return $this->hasMany(BookingWarning::class);
    }

    /** @return array{max_absences:int, window_months:int, block_days:int} */
    public static function penaltyPolicy(): array
    {
        $cfg = config('appointments.penalty', []);

        return [
            'max_absences'  => (int) ($cfg['max_absences'] ?? 3),
            'window_months' => (int) ($cfg['window_months'] ?? 6),
            'block_days'    => (int) ($cfg['block_days'] ?? 14),
        ];
    }

    /**
     * أحدث الإنذارات خلال مدة السياسة، الأحدث أولًا (توقيت كل إنذار):
     * - غياب غير معذور عن موعد إيداع (فوات موعد الاستلام لا يُعاقَب عليه، فالوثيقة تبقى بانتظاره)؛
     * - إلغاء متأخر لموعد إيداع، أو غياب حُذف ملفه (سجلّ booking_warnings، لأن الحذف يشمل الموعد نفسه).
     *
     * @return \Illuminate\Support\Collection<int, Carbon>
     */
    public function strikes(?int $limit = null): \Illuminate\Support\Collection
    {
        $policy = self::penaltyPolicy();
        $since  = now()->subMonths($policy['window_months']);
        $limit ??= $policy['max_absences'];

        $missed = $this->appointments()
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->where('appointments.kind', AppointmentKind::Deposit->value)
            ->where('appointments.status', AppointmentStatus::Missed->value)
            ->whereNull('appointments.excused_at')
            ->where('time_slots.ends_at', '>=', $since)
            ->orderByDesc('time_slots.ends_at')
            ->limit($limit)
            ->pluck('time_slots.ends_at');

        $warnings = $this->bookingWarnings()
            ->where('reason', '!=', BookingWarning::EXCUSED_ABSENCE)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->pluck('created_at');

        return $missed->merge($warnings)
            ->map(fn ($at) => Carbon::parse($at))
            ->sortDesc()
            ->values()
            ->take($limit);
    }

    /**
     * يتحقق مما إذا كان المواطن محظورًا مؤقتًا من الحجز: max_absences إنذارات
     * (غياب غير معذور أو إلغاء متأخر) خلال window_months = منع block_days من آخر إنذار.
     */
    public function bookingBlockedUntil(): ?Carbon
    {
        $policy  = self::penaltyPolicy();
        $strikes = $this->strikes();

        if ($strikes->count() < $policy['max_absences']) {
            return null;
        }

        $until = $strikes->first()->copy()->addDays($policy['block_days']);

        return $until->isFuture() ? $until : null;
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }
}
