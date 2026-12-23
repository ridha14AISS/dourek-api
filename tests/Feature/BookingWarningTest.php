<?php

namespace Tests\Feature;

use App\Enums\AppointmentKind;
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
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** الإلغاء والتأجيل في أي وقت؛ الإلغاء المتأخر لموعد إيداع = إنذار يُحتسب مع الغيابات */
class BookingWarningTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function citizen(): User
    {
        $this->seq++;
        $user = new User([
            'first_name' => 'مواطن', 'last_name' => "رقم {$this->seq}", 'phone' => sprintf('05500%05d', $this->seq),
            'password' => 'Password@123', 'is_active' => true,
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
        ]);
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function slotIn(int $hours): TimeSlot
    {
        $start = now()->addHours($hours)->startOfMinute();

        return TimeSlot::firstOrCreate(
            ['slot_date' => $start->toDateString(), 'start_time' => $start->format('H:i:s')],
            ['end_time' => $start->copy()->addMinutes(30)->format('H:i:s'), 'capacity' => 5],
        );
    }

    /** حجز موعد إيداع ثم نقله إلى فترة تبدأ بعد $hours ساعة (الحجز نفسه لا يُسمح إلا من الغد) */
    private function depositIn(User $citizen, int $hours, DocumentType $type = DocumentType::IdentityCard): Appointment
    {
        $appt = app(BookingService::class)->book($citizen, [
            'document_type' => $type->value, 'reason' => RequestReason::Renewal->value,
            'time_slot_id' => $this->slotIn(24 * 5 + $this->seq)->id,
        ]);
        $appt->update(['time_slot_id' => $this->slotIn($hours)->id]);

        return $appt->fresh();
    }

    private function missedDeposit(User $citizen, int $daysAgo): void
    {
        $appt = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value,
            'time_slot_id' => $this->slotIn(24 * 7 + $daysAgo)->id,
        ]);
        $appt->update(['status' => AppointmentStatus::Missed, 'time_slot_id' => $this->slotIn(-24 * $daysAgo)->id]);
        $appt->dossier->update(['status' => DossierStatus::Absent]);
    }

    public function test_early_cancel_has_no_warning_and_late_cancel_warns_the_citizen(): void
    {
        $citizen = $this->citizen();
        Sanctum::actingAs($citizen);

        $early = $this->depositIn($citizen, 72);
        $this->postJson("/api/citizen/appointments/{$early->id}/cancel")->assertOk()->assertJsonPath('warning', null);
        $this->assertSame(0, $citizen->bookingWarnings()->count());

        $late = $this->depositIn($citizen, 5, DocumentType::Passport);
        $receipt = $late->dossier->receipt_number;
        $this->postJson("/api/citizen/appointments/{$late->id}/cancel")
            ->assertOk()
            ->assertJsonPath('warning.count', 1)
            ->assertJsonPath('warning.max', 3)
            ->assertJsonPath('warning.blocked_until', null);

        // الملف حُذف كالعادة، والإنذار باقٍ ومعه إشعار
        $this->assertDatabaseMissing('dossiers', ['id' => $late->dossier_id]);
        $warning = $citizen->bookingWarnings()->sole();
        $this->assertSame($receipt, $warning->receipt_number);

        $notice = $citizen->notifications()->where('data->type', 'booking_warning')->sole();
        $this->assertSame('إنذار 1 من 3: إلغاء متأخر', $notice->data['title']);
        $this->assertStringContainsString('جواز السفر', $notice->data['message']);
        $this->assertNull($notice->data['dossier_id']);

        $this->getJson('/api/me')->assertJsonPath('data.warnings.count', 1)->assertJsonPath('data.warnings.max', 3);
    }

    public function test_pickup_cancel_never_warns(): void
    {
        $citizen = $this->citizen();
        $deposit = $this->depositIn($citizen, 72);
        $deposit->update(['status' => AppointmentStatus::Attended, 'checked_in_at' => now()]);
        $deposit->dossier->update(['status' => DossierStatus::Ready]);
        $pickup = Appointment::create([
            'dossier_id' => $deposit->dossier_id, 'kind' => AppointmentKind::Pickup, 'time_slot_id' => $this->slotIn(3)->id,
            'status' => AppointmentStatus::Booked, 'qr_token' => (string) Str::uuid(),
        ]);

        Sanctum::actingAs($citizen);
        $this->postJson("/api/citizen/appointments/{$pickup->id}/cancel")->assertOk()->assertJsonPath('warning', null);
        $this->assertSame(0, $citizen->bookingWarnings()->count());
        $this->assertSame(DossierStatus::Ready, $deposit->dossier->fresh()->status);
    }

    public function test_reschedule_is_allowed_any_time_before_the_appointment_but_not_after_it_starts(): void
    {
        $citizen = $this->citizen();
        Sanctum::actingAs($citizen);
        $appt = $this->depositIn($citizen, 4);
        $target = $this->slotIn(24 * 3);

        $this->postJson("/api/citizen/appointments/{$appt->id}/reschedule", ['time_slot_id' => $target->id])->assertOk();
        $this->assertSame($target->id, $appt->fresh()->time_slot_id);
        $this->assertSame(0, $citizen->bookingWarnings()->count()); // التأجيل بلا إنذار

        // بعد بداية الموعد: لا إلغاء ولا تأجيل
        $appt->update(['time_slot_id' => $this->slotIn(-1)->id]);
        $this->postJson("/api/citizen/appointments/{$appt->id}/cancel")->assertStatus(422)->assertJsonValidationErrors('appointment');
    }

    public function test_absences_and_late_cancels_add_up_to_a_booking_block(): void
    {
        $citizen = $this->citizen();
        $this->missedDeposit($citizen, 10);
        $this->missedDeposit($citizen, 3);
        $this->assertNull($citizen->bookingBlockedUntil());

        Sanctum::actingAs($citizen);
        $late = $this->depositIn($citizen, 6, DocumentType::DrivingLicense);
        $this->postJson("/api/citizen/appointments/{$late->id}/cancel")
            ->assertOk()
            ->assertJsonPath('warning.count', 3)
            ->assertJsonPath('warning.blocked_until', fn ($v) => is_string($v));

        $until = $citizen->bookingBlockedUntil();
        $this->assertNotNull($until);
        $this->assertSame(now()->addDays(14)->toDateString(), $until->toDateString());

        $notice = $citizen->notifications()->where('data->type', 'booking_warning')->sole();
        $this->assertSame('إنذار 3 من 3: إلغاء متأخر', $notice->data['title']);
        $this->assertStringContainsString($until->toDateString(), $notice->data['message']);

        // الحجز ممنوع برسالة تذكر الإنذارات
        $this->postJson('/api/citizen/dossiers', [
            'document_type' => 'identity_card', 'reason' => 'renewal', 'time_slot_id' => $this->slotIn(24 * 4)->id,
        ])->assertStatus(422)->assertJsonValidationErrors('time_slot_id');

        // الإنذارات الأقدم من 6 أشهر لا تُحتسب
        $citizen->bookingWarnings()->update(['created_at' => now()->subMonths(7)]);
        $this->assertSame(2, $citizen->strikes()->count());
    }

    public function test_reminder_link_warns_before_and_records_the_warning(): void
    {
        $citizen = $this->citizen();
        $appt = $this->depositIn($citizen, 2);
        $url = URL::temporarySignedRoute('appointments.cancel-signed', now()->addDay(), ['appointment' => $appt->id]);
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        $this->get($path)->assertOk()->assertSee('إنذارًا', false);
        $this->postJson($path)->assertOk()->assertJsonPath('warning.count', 1);
        $this->assertSame(1, $citizen->bookingWarnings()->count());
    }

    public function test_a_citizen_who_already_has_a_warning_can_still_cancel(): void
    {
        $citizen = $this->citizen();
        Sanctum::actingAs($citizen);

        // إشعار الإنذار الأول بلا dossier_id: لا يجوز أن يُفشل حذف الملف التالي
        foreach ([DocumentType::IdentityCard, DocumentType::Passport] as $i => $type) {
            $appt = $this->depositIn($citizen, 5, $type);
            $this->postJson("/api/citizen/appointments/{$appt->id}/cancel")->assertOk()->assertJsonPath('warning.count', $i + 1);
            $this->assertDatabaseMissing('dossiers', ['id' => $appt->dossier_id]);
        }
        $this->assertSame(2, $citizen->notifications()->where('data->type', 'booking_warning')->count());
    }
}
