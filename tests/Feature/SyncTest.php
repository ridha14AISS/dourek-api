<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** بصمة المزامنة بين الأجهزة: تتغير عند أي تغيير يخص الحساب، ولا تتغير بلا سبب */
class SyncTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $login): User
    {
        $user = new User([
            'first_name' => 'مستخدم', 'last_name' => 'تجريبي', 'password' => 'Password@123', 'is_active' => true,
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
        ] + ($role === UserRole::Citizen ? ['phone' => $login] : ['email' => $login]));
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function stamp(User $user): string
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/sync')->assertOk()->json('stamp');
    }

    public function test_citizen_stamp_changes_with_their_own_data_only(): void
    {
        $citizen = $this->user(UserRole::Citizen, '0550000001');
        $other = $this->user(UserRole::Citizen, '0550000002');
        $slot = TimeSlot::create(['slot_date' => today()->addDays(3)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);

        $s0 = $this->stamp($citizen);
        $this->assertSame($s0, $this->stamp($citizen)); // بلا تغيير: نفس البصمة

        // حجز من «جهاز آخر»
        $appt = app(BookingService::class)->book($citizen, ['document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id]);
        $s1 = $this->stamp($citizen);
        $this->assertNotSame($s0, $s1);

        // تغيير يخص مواطنًا آخر لا يمسّ بصمته
        app(BookingService::class)->book($other, ['document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id]);
        $this->assertSame($s1, $this->stamp($citizen));

        // العون يسجّل الحضور (تغيير الموعد)
        $this->travel(2)->seconds();
        $appt->update(['status' => AppointmentStatus::Attended, 'checked_in_at' => now()]);
        $s2 = $this->stamp($citizen);
        $this->assertNotSame($s1, $s2);

        // قراءة الإشعارات أو وصول إشعار جديد
        $citizen->notifications()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'x', 'data' => ['type' => 'x']]);
        $this->assertNotSame($s2, $this->stamp($citizen));
    }

    public function test_staff_stamp_changes_when_citizens_book_or_cancel(): void
    {
        $agent = $this->user(UserRole::Agent, 'agent@dourek.test');
        $citizen = $this->user(UserRole::Citizen, '0550000001');
        $slot = TimeSlot::create(['slot_date' => today()->addDays(3)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);

        $s0 = $this->stamp($agent);
        $this->assertSame($s0, $this->stamp($agent));

        $appt = app(BookingService::class)->book($citizen, ['document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id]);
        $s1 = $this->stamp($agent);
        $this->assertNotSame($s0, $s1);

        app(BookingService::class)->cancel($appt->fresh(), $citizen);
        $this->assertNotSame($s1, $this->stamp($agent));
    }

    public function test_sync_requires_login(): void
    {
        $this->getJson('/api/sync')->assertUnauthorized();
    }
}
