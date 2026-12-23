<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Appointment;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/** فتح القوائم يعالج ما فات المجدول حين كان الخادم نائمًا */
class OverdueCatchUpTest extends TestCase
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

    /** موعد إيداع غدًا من 11:00 إلى 11:30، والساعة الآن 09:00 */
    private function deposit(User $citizen): Appointment
    {
        $this->travelTo(now()->setTime(9, 0));
        $slot = TimeSlot::create(['slot_date' => today()->addDay()->toDateString(), 'start_time' => '11:00:00', 'end_time' => '11:30:00', 'capacity' => 5]);

        return app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id,
        ]);
    }

    public function test_agent_list_marks_overdue_appointments_absent_first(): void
    {
        $citizen = $this->user(UserRole::Citizen, '0550000001');
        $appt = $this->deposit($citizen);
        Sanctum::actingAs($this->user(UserRole::Agent, 'agent@dourek.test'));
        $url = '/api/agent/appointments?date='.$appt->timeSlot->slot_date->toDateString();

        // ضمن فترة السماح (10 دقائق): ما زال بانتظار الحضور
        $this->travelTo(today()->addDay()->setTime(11, 35));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.status.value', 'booked');

        // مساءً، والمجدول لم يعمل: القائمة نفسها تسجّل الغياب باسم النظام لا العون
        $this->travelTo(today()->setTime(18, 15));
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.status.value', 'missed')
            ->assertJsonPath('data.0.dossier.status.value', 'absent');
        $this->assertSame('system', ActivityLog::where('action', 'marked_absent')->sole()->actor_role);

        // فتحها مجددًا ثم عمل المجدول: لا يتكرر الإشعار ولا السجل
        $this->travel(2)->minutes();
        $this->getJson($url)->assertOk();
        Artisan::call('appointments:mark-absent');
        $this->assertSame(1, ActivityLog::where('action', 'marked_absent')->count());
        $this->assertSame(1, $citizen->notifications()->where('data->type', 'appointment_missed')->count());
    }

    public function test_citizen_space_makes_due_documents_ready_first(): void
    {
        $citizen = $this->user(UserRole::Citizen, '0550000001');
        $appt = $this->deposit($citizen);
        $appt->update(['status' => AppointmentStatus::Attended, 'checked_in_at' => now()]);
        $appt->dossier->update(['status' => DossierStatus::Received]);

        $this->travel(16)->days();
        Sanctum::actingAs($citizen);
        $this->getJson('/api/citizen/dossiers')->assertOk()
            ->assertJsonPath('data.0.status.value', 'ready')
            ->assertJsonPath('data.0.can_book_pickup', true);
    }

    public function test_it_runs_at_most_once_a_minute_and_a_failure_does_not_break_the_list(): void
    {
        Sanctum::actingAs($this->user(UserRole::Citizen, '0550000001'));

        Artisan::shouldReceive('call')->times(2)->andThrow(new RuntimeException('تعثّر')); // الأمران في أول طلب فقط
        $this->getJson('/api/citizen/dossiers')->assertOk();
        $this->getJson('/api/citizen/dossiers')->assertOk();
    }
}
