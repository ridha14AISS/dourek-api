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
use Illuminate\Http\UploadedFile;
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

    private function createCitizen(string $nin = '100000000000000001', string $email = 'citizen1@dourek.test'): User
    {
        $user = new User([
            'nin'        => $nin,
            'first_name' => 'أحمد',
            'last_name'  => 'بن علي',
            'email'      => $email,
            'phone'      => '0550123456',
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

    private function sampleFiles(array $kinds = ['birth_certificate', 'residence_certificate']): array
    {
        $files = [];
        foreach ($kinds as $kind) {
            $files[$kind] = UploadedFile::fake()->create("{$kind}.pdf", 120, 'application/pdf');
        }
        return $files;
    }

    /** RG01: رقم التعريف الوطني NIN من 18 رقمًا وفريد */
    public function test_rg01_citizen_registration_validates_unique_18_digit_nin(): void
    {
        $payload = [
            'nin'                   => '123456789012345678',
            'first_name'            => 'رضا',
            'last_name'             => 'عيساني',
            'phone'                 => '0661234567',
            'password'              => 'Secret@123',
            'password_confirmation' => 'Secret@123',
        ];

        $this->postJson('/api/register', $payload)->assertCreated();

        // محاولة التسجيل بنفس الـ NIN مرة ثانية ترفض بـ 422
        $this->postJson('/api/register', $payload)->assertStatus(422);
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
        ], $this->sampleFiles());

        // الحجز الثاني لنفس الوثيقة (بطاقة التعريف) يرفض
        $this->expectException(ValidationException::class);
        $service->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'birth_date'    => '1999-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر تيارت',
            'time_slot_id'  => $slot2->id,
        ], $this->sampleFiles());
    }

    /** RG03 + شرط الأماكن: لا يمكن تجاوز سعة الفترة عند حجز آخر مكان */
    public function test_rg03_and_capacity_limit_prevents_overbooking_last_seat(): void
    {
        $citizen1 = $this->createCitizen('100000000000000001', 'c1@dourek.test');
        $citizen2 = $this->createCitizen('100000000000000002', 'c2@dourek.test');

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
        ], $this->sampleFiles());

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
            ], $this->sampleFiles());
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
        ], $this->sampleFiles());
    }

    /** RG07: الإلغاء مسموح قبل 24 ساعة وممنوع في أقل من 24 ساعة */
    public function test_rg07_cancel_requires_at_least_24_hours_notice(): void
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
        ], $this->sampleFiles());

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
            ->assertStatus(422);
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
        ], $this->sampleFiles());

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
        ], $this->sampleFiles());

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
        ], $this->sampleFiles());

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

        $this->assertSame(AppointmentStatus::Cancelled, $appointment->fresh()->status);
        $this->assertSame(DossierStatus::Cancelled, $appointment->dossier->fresh()->status);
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
        ], $this->sampleFiles());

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
}