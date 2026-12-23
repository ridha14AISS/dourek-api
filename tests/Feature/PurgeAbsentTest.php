<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ملف الغائب يُحذف بعد انتهاء اليوم، والإنذار والإشعار والإحصائيات تبقى */
class PurgeAbsentTest extends TestCase
{
    use RefreshDatabase;

    private User $citizen;

    private Appointment $appt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(9, 0));
        $this->citizen = $this->user(UserRole::Citizen, ['phone' => '0550000001']);
        $slot = TimeSlot::create(['slot_date' => today()->addDay()->toDateString(), 'start_time' => '11:00:00', 'end_time' => '11:30:00', 'capacity' => 5]);
        $this->appt = app(BookingService::class)->book($this->citizen, [
            'document_type' => DocumentType::IdentityCard->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id,
        ]);

        $this->travelTo(today()->addDay()->setTime(12, 0));
        $this->artisan('appointments:mark-absent');
        $this->assertSame(DossierStatus::Absent, $this->appt->dossier->fresh()->status);
    }

    private function user(UserRole $role, array $attrs): User
    {
        $user = new User([
            'first_name' => 'مستخدم', 'last_name' => 'تجريبي', 'password' => 'Password@123', 'is_active' => true,
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
        ] + $attrs);
        $user->role = $role;
        $user->save();

        return $user;
    }

    public function test_absent_dossier_stays_until_midnight_then_is_deleted_and_the_warning_remains(): void
    {
        $this->travelTo(today()->setTime(23, 55));
        $this->artisan('dossiers:purge-absent');
        $this->assertDatabaseHas('dossiers', ['id' => $this->appt->dossier_id]);
        $this->assertSame(1, $this->citizen->strikes()->count());
        $strike = $this->citizen->strikes()->first()->toDateTimeString();

        $this->travelTo(today()->addDay()->setTime(0, 5));
        $this->artisan('dossiers:purge-absent');
        $this->artisan('dossiers:purge-absent');
        $this->assertDatabaseMissing('dossiers', ['id' => $this->appt->dossier_id]);
        $this->assertDatabaseMissing('appointments', ['id' => $this->appt->id]);

        // إنذار واحد لا اثنان، وبالتوقيت نفسه
        $this->assertSame([$strike], $this->citizen->strikes()->map->toDateTimeString()->all());

        $notice = $this->citizen->notifications()->sole();
        $this->assertSame('appointment_missed', $notice->data['type']);
        $this->assertNull($notice->data['dossier_id']);

        Sanctum::actingAs($this->user(UserRole::Admin, ['email' => 'admin@dourek.test']));
        $this->getJson('/api/admin/stats')->assertOk()->assertJsonPath('appointments.missed', 1);
    }

    public function test_reversed_absence_is_kept_and_excused_absence_is_deleted_without_a_warning(): void
    {
        $agent = $this->user(UserRole::Agent, ['email' => 'agent@dourek.test']);
        Sanctum::actingAs($agent);
        $url = "/api/agent/appointments/{$this->appt->id}/revert-absence";

        $this->postJson($url, ['mode' => 'excuse', 'reason' => 'مرض'])->assertOk();
        $this->travel(1)->days();
        $this->artisan('dossiers:purge-absent');
        $this->assertDatabaseMissing('dossiers', ['id' => $this->appt->dossier_id]);
        $this->assertSame(0, $this->citizen->strikes()->count());
        $this->assertDatabaseHas('booking_warnings', ['reason' => 'excused_absence']);
    }

    public function test_attendance_corrected_the_same_day_keeps_the_dossier(): void
    {
        Sanctum::actingAs($this->user(UserRole::Agent, ['email' => 'agent@dourek.test']));
        $this->postJson("/api/agent/appointments/{$this->appt->id}/revert-absence", ['mode' => 'attended', 'reason' => 'نسيت المسح'])->assertOk();

        $this->travel(2)->days();
        $this->artisan('dossiers:purge-absent');
        $this->assertSame(DossierStatus::Received, $this->appt->dossier->fresh()->status);
        $this->assertSame(0, $this->citizen->strikes()->count());
    }

    public function test_citizen_cannot_erase_the_warning_by_deleting_the_dossier(): void
    {
        Sanctum::actingAs($this->citizen);
        $this->deleteJson("/api/citizen/dossiers/{$this->appt->dossier_id}")->assertOk();
        $this->assertSame(1, $this->citizen->strikes()->count());
    }
}
