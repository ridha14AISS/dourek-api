<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DourekSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function createCitizen(string $phone = '0550000001', string $email = 'citizen1@dourek.test'): User
    {
        $user = new User([
            'first_name' => 'أحمد',
            'last_name'  => 'بن علي',
            'birth_date' => '1999-05-15',
            'birth_place' => 'تيارت',
            'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
            'email'      => $email,
            'phone'      => $phone,
            'password'   => 'Password@123',
            'is_active'  => true,
        ]);
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function createStaff(UserRole $role, string $email): User
    {
        $user = new User([
            'first_name' => 'موظف',
            'last_name'  => 'بلدية',
            'email'      => $email,
            'password'   => 'Password@123',
            'is_active'  => true,
        ]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function createFutureSlot(int $daysAhead = 3, int $capacity = 5, string $start = '09:00:00'): TimeSlot
    {
        return TimeSlot::create([
            'slot_date'  => today()->addDays($daysAhead)->toDateString(),
            'start_time' => $start,
            'end_time'   => '09:30:00',
            'capacity'   => $capacity,
        ]);
    }

    /** RG01: الحساب يُنشأ برقم هاتف فريد */
    public function test_rg01_citizen_registration_requires_a_unique_phone(): void
    {
        $payload = [
            'first_name'            => 'رضا',
            'last_name'             => 'عيساني',
            'birth_date'            => '1995-04-12',
            'wilaya_code'           => '14',
            'commune_id'            => 483,
            'phone'                 => '0661234567',
            'password'              => 'Secret@123',
            'password_confirmation' => 'Secret@123',
        ];

        $this->postJson('/api/register', $payload)->assertCreated();

        // التسجيل بالرقم نفسه مرة ثانية يُرفض
        $this->postJson('/api/register', $payload)->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    /** RG02: لا يمكن حجز موعدين نشطين لنفس نوع الوثيقة ويجوز لوثيقة مختلفة */
    public function test_rg02_prevents_duplicate_active_dossier_for_same_document_type(): void
    {
        $citizen = $this->createCitizen();
        $slot1   = $this->createFutureSlot(2, 5, '08:00:00');
        $slot2   = $this->createFutureSlot(2, 5, '08:30:00');
        $service = app(BookingService::class);

        // الحجز الأول لبطاقة التعريف ينجح
        $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر تيارت',
            'time_slot_id'  => $slot1->id,
        ]);

        // الحجز الثاني لنفس الوثيقة (بطاقة التعريف) يرفض
        $this->expectException(ValidationException::class);
        $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر تيارت',
            'time_slot_id'  => $slot2->id,
        ]);
    }

    /** RG03 + شرط الأماكن: لا يمكن تجاوز سعة الفترة عند حجز آخر مكان */
    public function test_rg03_and_capacity_limit_prevents_overbooking_last_seat(): void
    {
        $citizen1 = $this->createCitizen('0500000001', 'c1@dourek.test');
        $citizen2 = $this->createCitizen('0500000002', 'c2@dourek.test');

        // فترة بسعة مقعد واحد فقط (capacity = 1)
        $slot    = $this->createFutureSlot(3, 1);
        $service = app(BookingService::class);

        // المواطن الأول يحجز المقعد الوحيد بنجاح
        $service->book($citizen1, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1998-01-01',
            'birth_place'   => 'تيارت',
            'address'       => 'وسط المدينة',
            'time_slot_id'  => $slot->id,
        ]);

        // المواطن الثاني يحاول حجز نفس الفترة الممتلئة فيُرفض
        $failed = false;
        try {
            $service->book($citizen2, [
                'document_type' => DocumentType::IdentityCard->value,
                'reason'        => RequestReason::FirstTime->value,
                'birth_date'    => '1997-02-02',
                'birth_place'   => 'تيارت',
                'address'       => 'وسط المدينة',
                'time_slot_id'  => $slot->id,
            ]);
        } catch (ValidationException $e) {
            $failed = true;
            $this->assertArrayHasKey('time_slot_id', $e->errors());
        }

        $this->assertTrue($failed, 'كان يجب رفض الحجز بعد امتلاء الفترة');
        $this->assertSame(1, Appointment::where('time_slot_id', $slot->id)->count());
    }

    /** RG04: منع الحجز في اليوم نفسه أو في تاريخ سابق */
    public function test_rg04_cannot_book_slot_on_same_day(): void
    {
        $citizen   = $this->createCitizen();
        $todaySlot = TimeSlot::create([
            'slot_date'  => today()->toDateString(),
            'start_time' => '10:00:00',
            'end_time'   => '10:30:00',
            'capacity'   => 5,
        ]);

        $this->expectException(ValidationException::class);

        app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $todaySlot->id,
        ]);
    }

    /** RG07: الإلغاء متاح في أي وقت قبل الموعد، وقبل أقل من 24 ساعة يُسجَّل إنذارًا */
    public function test_rg07_late_cancel_is_allowed_with_a_warning(): void
    {
        $citizen     = $this->createCitizen();
        $slotFar     = $this->createFutureSlot(4, 5);
        $service     = app(BookingService::class);
        $appointment = $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slotFar->id,
        ]);

        // نقرب موعد الفترة ليصبح بعد 10 ساعات فقط من الآن (أقل من 24 ساعة)
        $nearSlot = TimeSlot::create([
            'slot_date'  => now()->addHours(10)->toDateString(),
            'start_time' => now()->addHours(10)->format('H:i:s'),
            'end_time'   => now()->addHours(10)->addMinutes(30)->format('H:i:s'),
            'capacity'   => 5,
        ]);
        $appointment->update(['time_slot_id' => $nearSlot->id]);

        Sanctum::actingAs($citizen);
        $this->postJson("/api/citizen/appointments/{$appointment->id}/cancel")
            ->assertOk()
            ->assertJsonPath('warning.count', 1)
            ->assertJsonPath('warning.max', 3);
        $this->assertSame(1, $citizen->bookingWarnings()->count());
    }

    /** EF17 + RG06: أمر تعليم الغائبين يحول الموعد الفائت إلى غائب ويسمح بالحجز مجددًا */
    public function test_ef17_and_rg06_mark_absent_command_allows_citizen_to_rebook(): void
    {
        $citizen     = $this->createCitizen();
        $slot        = $this->createFutureSlot(3, 5);
        $service     = app(BookingService::class);
        $appointment = $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot->id,
        ]);

        // نقل الموعد إلى يوم أمس لمحاكاة فوات الموعد
        $pastSlot = TimeSlot::create([
            'slot_date'  => today()->subDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time'   => '09:30:00',
            'capacity'   => 5,
        ]);
        $appointment->update(['time_slot_id' => $pastSlot->id]);

        // تشغيل الأمر المجدول
        $this->artisan('appointments:mark-absent')->assertSuccessful();

        $this->assertSame(AppointmentStatus::Missed, $appointment->fresh()->status);
        $this->assertSame(DossierStatus::Absent, $appointment->dossier->fresh()->status);

        // RG06: المواطن الغائب يستطيع الحجز من جديد لنفس الوثيقة
        $newSlot        = $this->createFutureSlot(5, 5);
        $newAppointment = $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $newSlot->id,
        ]);

        $this->assertSame(AppointmentStatus::Booked, $newAppointment->status);
    }

    /** EF13 + EF16: إغلاق يوم فيه مواعيد يشترط التأكيد ويلغي المواعيد إداريًا */
    public function test_ef13_ef16_admin_day_closure_cancels_booked_appointments(): void
    {
        $citizen     = $this->createCitizen();
        $admin       = $this->createStaff(UserRole::Admin, 'admin@dourek.test');
        $slot        = $this->createFutureSlot(4, 5);
        $appointment = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot->id,
        ]);

        Sanctum::actingAs($admin);

        // بدون cancel_appointments=true يرفض بـ 422
        $this->postJson('/api/admin/closed-days', [
            'date'   => $slot->slot_date->toDateString(),
            'reason' => 'عطل تقني',
        ])->assertStatus(422);

        // مع cancel_appointments=true ينجح ويلغي الموعد
        $this->postJson('/api/admin/closed-days', [
            'date'                => $slot->slot_date->toDateString(),
            'reason'              => 'عطل تقني',
            'cancel_appointments' => true,
        ])->assertCreated()
          ->assertJsonPath('cancelled_appointments', 1);

        // موعد الإيداع يُلغى ويُحذف ملفه نهائيًا، ويبقى للمواطن إشعار بالسبب
        $this->assertDatabaseMissing('appointments', ['id' => $appointment->id]);
        $this->assertDatabaseMissing('dossiers', ['id' => $appointment->dossier_id]);

        $notice = $citizen->notifications()->latest()->first();
        $this->assertSame('appointment_cancelled', $notice->data['type']);
        $this->assertStringContainsString('عطل تقني', $notice->data['message']);
        $this->assertStringContainsString('حُذف ملف الطلب', $notice->data['message']);
        $this->assertNull($notice->data['dossier_id']);
        $this->assertSame($appointment->dossier->receipt_number, $notice->data['receipt_number']);
    }

    /** التسلسل الهرمي للصلاحيات + تحميل وصل الموعد PDF (EF04) */
    public function test_role_hierarchy_and_pdf_receipt_generation(): void
    {
        $citizen = $this->createCitizen();
        $agent   = $this->createStaff(UserRole::Agent, 'agent@dourek.test');
        $admin   = $this->createStaff(UserRole::Admin, 'admin@dourek.test');
        $slot    = $this->createFutureSlot(3, 5);

        $appointment = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot->id,
        ]);

        // المواطن يستطيع تحميل وصل الموعد PDF ولا يستطيع دخول مسارات العون
        Sanctum::actingAs($citizen);
        $this->get("/api/citizen/appointments/{$appointment->id}/receipt")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->getJson('/api/agent/appointments')->assertForbidden();

        // العون يدخل مسارات العون ولا يستطيع دخول مسارات المدير
        Sanctum::actingAs($agent);
        $this->getJson('/api/agent/appointments')->assertOk();
        $this->getJson('/api/admin/stats')->assertForbidden();

        // المدير يدخل مسارات العون ومسارات المدير معًا
        Sanctum::actingAs($admin);
        $this->getJson('/api/agent/appointments')->assertOk();
        $this->getJson('/api/admin/stats')->assertOk();
    }

    /** فترة السماح (Grace Period) + إلغاء الغياب (عذر مقبول أو تصحيح حضور) + عقوبة الغياب المتكرر */
    public function test_absence_grace_period_revert_absence_and_repeat_penalty(): void
    {
        $citizen = $this->createCitizen();
        $agent   = $this->createStaff(UserRole::Agent, 'agent2@dourek.test');
        $service = app(BookingService::class);

        // 1) موعد انتهى قبل 5 دقائق فقط (أقل من فترة السماح 10 دقائق) -> لا يُوسم كغائب
        $slot1 = $this->createFutureSlot(2, 5);
        $appt1 = $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot1->id,
        ]);

        $recentPastSlot = TimeSlot::create([
            'slot_date'  => now()->subMinutes(5)->toDateString(),
            'start_time' => now()->subMinutes(35)->format('H:i:s'),
            'end_time'   => now()->subMinutes(5)->format('H:i:s'),
            'capacity'   => 5,
        ]);
        $appt1->update(['time_slot_id' => $recentPastSlot->id]);

        $this->artisan('appointments:mark-absent')->assertSuccessful();
        $this->assertSame(AppointmentStatus::Booked, $appt1->fresh()->status);

        // 2) نقل الموعد إلى يوم أمس (بعد فترة السماح) -> يُوسم كغائب
        $oldSlot1 = TimeSlot::create([
            'slot_date'  => today()->subDays(3)->toDateString(),
            'start_time' => '09:00:00',
            'end_time'   => '09:30:00',
            'capacity'   => 5,
        ]);
        $appt1->update(['time_slot_id' => $oldSlot1->id]);

        $this->artisan('appointments:mark-absent')->assertSuccessful();
        $this->assertSame(AppointmentStatus::Missed, $appt1->fresh()->status);
        $this->assertSame(DossierStatus::Absent, $appt1->dossier->fresh()->status);

        // 3) العون يُلغي الغياب بوضع "عذر مقبول" (excuse) -> يبقى absent لكن يُسجل excused_at
        Sanctum::actingAs($agent);
        $this->postJson("/api/agent/appointments/{$appt1->id}/revert-absence", [
            'mode'   => 'excuse',
            'reason' => 'شهادة طبية مبررة',
        ])->assertOk();

        $this->assertNotNull($appt1->fresh()->excused_at);
        $this->assertSame(DossierStatus::Absent, $appt1->dossier->fresh()->status);

        // 4) لو تغيرت حالة الملف إلى حالة متقدمة (مثلًا Processing) برغم بقاء الموعد Missed، يرفض الحارس العملية
        $appt1->dossier->update(['status' => DossierStatus::Processing]);
        $this->postJson("/api/agent/appointments/{$appt1->id}/revert-absence", [
            'mode'   => 'attended',
            'reason' => 'محاولة إعادة ملف متقدم بالخطأ',
        ])->assertStatus(422);

        // نعيد الملف إلى Absent ثم نختبر التصحيح السليم إلى "حضر" (attended) -> يتحول الموعد إلى Attended والملف إلى Received
        $appt1->dossier->update(['status' => DossierStatus::Absent]);
        $this->postJson("/api/agent/appointments/{$appt1->id}/revert-absence", [
            'mode'   => 'attended',
            'reason' => 'حضر المواطن وتعذّر المسح الضوئي حينها',
        ])->assertOk();

        $this->assertSame(AppointmentStatus::Attended, $appt1->fresh()->status);
        $this->assertSame(DossierStatus::Received, $appt1->dossier->fresh()->status);

        // ننهي هذا الملف إلى جاهز حتى نختبر عقوبة 3 غيابات غير معذورة
        $appt1->dossier->update(['status' => DossierStatus::Ready]);

        // 5) إحداث 3 غيابات غير معذورة خلال النافذة الزمنية -> يُحظر المواطن مؤقتًا من الحجز
        for ($i = 1; $i <= 3; $i++) {
            $fSlot = $this->createFutureSlot(3 + $i, 5);
            $a     = $service->book($citizen, [
                'document_type' => DocumentType::IdentityCard->value,
                'reason'        => RequestReason::FirstTime->value,
                'birth_date'    => '1999-05-15',
                'birth_place'   => 'تيارت',
                'address'       => 'حي النصر',
                'time_slot_id'  => $fSlot->id,
            ]);

            $pSlot = TimeSlot::create([
                'slot_date'  => today()->subDays($i)->toDateString(),
                'start_time' => '10:00:00',
                'end_time'   => '10:30:00',
                'capacity'   => 5,
            ]);
            $a->update(['time_slot_id' => $pSlot->id]);
            $this->artisan('appointments:mark-absent')->assertSuccessful();
        }

        $this->assertNotNull($citizen->fresh()->bookingBlockedUntil());

        // محاولة الحجز الرابعة تُرفض بسبب العقوبة المؤقتة
        $blockedSlot = $this->createFutureSlot(10, 5);
        $this->expectException(ValidationException::class);
        $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $blockedSlot->id,
        ]);
    }

    /** التذكيرات (24h/2h) + الإلغاء بضغطة واحدة عبر الرابط الموقّع + إشعار قائمة الانتظار */
    public function test_reminders_signed_cancel_and_waitlist_notification(): void
    {
        $citizen1 = $this->createCitizen('0500000011', 'c11@dourek.test');
        $citizen2 = $this->createCitizen('0500000012', 'c12@dourek.test');
        $service  = app(BookingService::class);

        // فترة بعد 24 ساعة بالضبط (ضمن نافذة 23..25 ساعة)
        $target = now()->addHours(24);
        $slot   = TimeSlot::create([
            'slot_date'  => $target->toDateString(),
            'start_time' => $target->format('H:i:s'),
            'end_time'   => $target->copy()->addMinutes(30)->format('H:i:s'),
            'capacity'   => 1,
        ]);

        $appointment = $service->book($citizen1, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot->id,
        ]);

        // المواطن الثاني ينضم لقائمة الانتظار على نفس الفترة الممتلئة
        Sanctum::actingAs($citizen2);
        $this->postJson('/api/citizen/waitlist', ['time_slot_id' => $slot->id])
            ->assertCreated();

        // تشغيل أمر التذكيرات -> يُرسل تذكير 24h مع رابط إلغاء موقّع
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->assertNotNull($appointment->fresh()->reminded_24h_at);

        $reminderNotification = $citizen1->notifications()->latest()->first();
        $this->assertNotNull($reminderNotification);
        $this->assertSame('appointment_reminder', $reminderNotification->data['type']);
        $cancelUrl = $reminderNotification->data['cancel_url'];
        $this->assertNotEmpty($cancelUrl);

        // أ) فتح الرابط الموقّع بطلب GET (معاينة الروابط التلقائية) يعرض صفحة التأكيد فقط ولا يلغي الموعد
        $pathAndQuery = parse_url($cancelUrl, PHP_URL_PATH) . '?' . parse_url($cancelUrl, PHP_URL_QUERY);
        $this->get($pathAndQuery)
            ->assertOk()
            ->assertSee('تأكيد إلغاء الموعد');
        $this->assertSame(AppointmentStatus::Booked, $appointment->fresh()->status);

        // ب) إرسال طلب POST إلى الرابط الموقّع ينفذ الإلغاء فعليًا
        $this->postJson($pathAndQuery)->assertOk();

        // إلغاء موعد الإيداع يحذف الملف نهائيًا بموعده وإشعاراته (ومنها إشعار التذكير)
        $this->assertDatabaseMissing('appointments', ['id' => $appointment->id]);
        $this->assertDatabaseMissing('dossiers', ['id' => $appointment->dossier_id]);
        $this->assertDatabaseMissing('notifications', ['id' => $reminderNotification->id]);

        // التحقق من إشعار المواطن الثاني في قائمة الانتظار بتوفّر المقعد
        $waitlistNotif = $citizen2->notifications()->latest()->first();
        $this->assertNotNull($waitlistNotif);
        $this->assertSame('slot_available', $waitlistNotif->data['type']);
    }
}