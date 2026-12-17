<?php

namespace Tests\Feature;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** موعد استلام الوثيقة الجاهزة من البلدية */
class PickupAppointmentTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function citizen(): User
    {
        $this->seq++;

        $user = new User([
            'nin' => sprintf('2000000000000%05d', $this->seq), 'first_name' => 'مواطن', 'last_name' => "رقم {$this->seq}",
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
            'phone' => sprintf('05500%05d', $this->seq), 'password' => 'Password@123', 'is_active' => true,
        ]);
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function staff(UserRole $role, string $email): User
    {
        $user = new User(['first_name' => 'موظف', 'last_name' => 'بلدية', 'email' => $email, 'password' => 'Password@123', 'is_active' => true]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function slot(int $daysAhead, int $capacity = 5, int $priority = 0, string $start = '10:00:00'): TimeSlot
    {
        return TimeSlot::create([
            'slot_date' => today()->addDays($daysAhead)->toDateString(), 'start_time' => $start,
            'end_time' => substr($start, 0, 3) . '30:00', 'capacity' => $capacity, 'priority_capacity' => $priority,
        ]);
    }

    /** ملف وُدع ثم أصبحت وثيقته جاهزة */
    private function readyDossier(?User $citizen = null, bool $student = false): Dossier
    {
        $citizen ??= $this->citizen();

        $appointment = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'is_student'    => $student,
            'time_slot_id'  => TimeSlot::firstOrCreate(
                ['slot_date' => today()->addDays(20)->toDateString(), 'start_time' => '08:00:00'],
                ['end_time' => '08:30:00', 'capacity' => 50]
            )->id,
        ]);

        $appointment->update(['status' => AppointmentStatus::Attended]);
        $appointment->dossier->update(['status' => DossierStatus::Ready]);

        return $appointment->dossier->fresh();
    }

    private function bookPickup(Dossier $dossier, TimeSlot $slot)
    {
        Sanctum::actingAs($dossier->citizen);

        return $this->postJson("/api/citizen/dossiers/{$dossier->id}/pickup", ['time_slot_id' => $slot->id]);
    }

    public function test_pickup_can_only_be_booked_for_a_ready_document_and_once(): void
    {
        $dossier = $this->readyDossier();
        $dossier->update(['status' => DossierStatus::Processing]);
        $slot = $this->slot(3);

        $this->bookPickup($dossier, $slot)->assertStatus(422)->assertJsonValidationErrors('dossier');

        $dossier->update(['status' => DossierStatus::Ready]);

        $this->bookPickup($dossier, $slot)->assertCreated()
            ->assertJsonPath('data.kind.value', 'pickup')
            ->assertJsonPath('data.status.value', 'booked');

        $this->bookPickup($dossier, $this->slot(4))->assertStatus(422)->assertJsonValidationErrors('dossier');

        // القائمة تعرض موعدي الإيداع والاستلام، ولا تعرض زر الحجز من جديد
        $this->getJson('/api/citizen/dossiers')->assertOk()
            ->assertJsonPath('data.0.appointment.kind.value', 'deposit')
            ->assertJsonPath('data.0.pickup_appointment.kind.value', 'pickup')
            ->assertJsonPath('data.0.can_book_pickup', false);
    }

    public function test_another_citizen_cannot_book_a_pickup_for_my_dossier(): void
    {
        $dossier = $this->readyDossier();

        Sanctum::actingAs($this->citizen());
        $this->postJson("/api/citizen/dossiers/{$dossier->id}/pickup", ['time_slot_id' => $this->slot(3)->id])->assertNotFound();
    }

    public function test_pickups_share_slot_capacity_but_not_the_student_quota(): void
    {
        // فترة بعد 5 أيام: مكانان، أحدهما محجوز للتلاميذ
        $slot = $this->slot(5, 2, 1);

        // وثيقة تلميذ جاهزة يُحجز استلامها في هذه الفترة: يشغل مكانًا، لكنه ليس من حصة التلاميذ
        $this->bookPickup($this->readyDossier(null, true), $slot)->assertCreated();

        Sanctum::actingAs($this->citizen());
        $this->postJson('/api/citizen/dossiers', [
            'document_type' => 'identity_card', 'reason' => 'renewal', 'time_slot_id' => $slot->id,
        ])->assertStatus(422); // المكان الباقي محجوز للتلاميذ

        Sanctum::actingAs($this->citizen());
        $this->postJson('/api/citizen/dossiers', [
            'document_type' => 'identity_card', 'reason' => 'first_time', 'is_student' => true, 'time_slot_id' => $slot->id,
        ])->assertCreated();

        // الفترة ممتلئة الآن، للاستلام أيضًا
        $this->bookPickup($this->readyDossier(), $slot)->assertStatus(422)->assertJsonValidationErrors('time_slot_id');
    }

    public function test_cancelling_a_pickup_keeps_the_document_ready_and_rebooking_reuses_the_row(): void
    {
        $dossier = $this->readyDossier();
        $first   = $this->bookPickup($dossier, $this->slot(3))->assertCreated()->json('data');

        $this->postJson("/api/citizen/appointments/{$first['id']}/cancel")->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled');

        $this->assertSame(DossierStatus::Ready, $dossier->fresh()->status);
        $this->getJson('/api/citizen/dossiers')->assertJsonPath('data.0.can_book_pickup', true);

        $second = $this->bookPickup($dossier, $this->slot(4))->assertCreated()->json('data');

        $this->assertSame($first['id'], $second['id']);
        $this->assertNotSame($first['qr_token'], $second['qr_token']);
        $this->assertSame(1, Appointment::where('dossier_id', $dossier->id)->where('kind', 'pickup')->count());
    }

    public function test_rescheduling_a_pickup_keeps_the_document_ready(): void
    {
        $dossier = $this->readyDossier();
        $id      = $this->bookPickup($dossier, $this->slot(3))->json('data.id');
        $to      = $this->slot(6);

        $this->postJson("/api/citizen/appointments/{$id}/reschedule", ['time_slot_id' => $to->id])->assertOk()
            ->assertJsonPath('data.date', $to->slot_date->toDateString());

        $this->assertSame(DossierStatus::Ready, $dossier->fresh()->status);
    }

    public function test_scanning_a_pickup_hands_the_document_over(): void
    {
        $dossier = $this->readyDossier();
        $pickup  = Appointment::findOrFail($this->bookPickup($dossier, $this->slot(3))->json('data.id'));
        $pickup->update(['time_slot_id' => TimeSlot::create([
            'slot_date' => today()->toDateString(), 'start_time' => '23:00:00', 'end_time' => '23:59:00', 'capacity' => 5,
        ])->id]);

        Sanctum::actingAs($this->staff(UserRole::Agent, 'agent@dourek.test'));

        $this->getJson('/api/agent/appointments')->assertOk()
            ->assertJsonPath('data.0.kind.value', 'pickup');

        $this->postJson('/api/agent/check-in', ['qr_token' => $pickup->qr_token])->assertOk()
            ->assertJsonPath('data.dossier.status.value', 'delivered');

        $this->assertSame(AppointmentStatus::Attended, $pickup->fresh()->status);
        $this->assertSame(DossierStatus::Delivered, $dossier->fresh()->status);

        // رمز مستعمل لا يُقبل مرة ثانية
        $this->postJson('/api/agent/check-in', ['qr_token' => $pickup->qr_token])->assertStatus(422);

        // ملف مُسلَّم يستطيع المواطن حذفه من قائمته
        Sanctum::actingAs($dossier->citizen);
        $this->deleteJson("/api/citizen/dossiers/{$dossier->id}")->assertOk();
    }

    public function test_missing_a_pickup_keeps_the_document_ready_and_is_not_penalized(): void
    {
        config(['appointments.penalty' => ['max_absences' => 1, 'window_months' => 6, 'block_days' => 14]]);

        $dossier = $this->readyDossier();
        $pickup  = Appointment::findOrFail($this->bookPickup($dossier, $this->slot(3))->json('data.id'));
        $pickup->update(['time_slot_id' => TimeSlot::create([
            'slot_date' => today()->subDay()->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5,
        ])->id]);

        $this->artisan('appointments:mark-absent')->assertSuccessful();

        $this->assertSame(AppointmentStatus::Missed, $pickup->fresh()->status);
        $this->assertSame(DossierStatus::Ready, $dossier->fresh()->status);
        $this->assertSame('pickup_missed', $dossier->citizen->notifications()->first()->data['type']);

        // لا عقوبة: يحجز موعد استلام آخر ويستطيع طلب وثيقة أخرى
        $this->assertNull($dossier->citizen->fresh()->bookingBlockedUntil());
        $this->bookPickup($dossier, $this->slot(4))->assertCreated();
    }

    public function test_closing_a_day_cancels_its_pickups_but_not_the_ready_document(): void
    {
        $dossier = $this->readyDossier();
        $slot    = $this->slot(4);
        $id      = $this->bookPickup($dossier, $slot)->json('data.id');

        Sanctum::actingAs($this->staff(UserRole::Admin, 'admin@dourek.test'));
        $this->postJson('/api/admin/closed-days', [
            'date' => $slot->slot_date->toDateString(), 'reason' => 'عطلة', 'cancel_appointments' => true,
        ])->assertCreated()->assertJsonPath('cancelled_appointments', 1);

        $this->assertSame(AppointmentStatus::Cancelled, Appointment::find($id)->status);
        $this->assertSame(DossierStatus::Ready, $dossier->fresh()->status);
        $this->assertSame('book_pickup', $dossier->citizen->notifications()->first()->data['action']);
    }

    public function test_ready_notification_invites_the_citizen_to_book_a_pickup(): void
    {
        $dossier = $this->readyDossier();
        $dossier->update(['status' => DossierStatus::Processing]);

        $agent = $this->staff(UserRole::Agent, 'agent@dourek.test');
        Sanctum::actingAs($agent);
        $this->patchJson("/api/agent/dossiers/{$dossier->id}/status", ['status' => 'ready'])->assertOk();

        $notification = $dossier->citizen->notifications()->sole();
        $this->assertSame('dossier_ready', $notification->data['type']);
        $this->assertSame('book_pickup', $notification->data['action']);
        $this->assertSame(AppointmentKind::Deposit, $dossier->appointment->kind);
    }
}
