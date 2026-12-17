<?php

namespace Tests\Feature;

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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** حصة التلاميذ + التنظيف + حماية سجل التدقيق */
class StudentPriorityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(UserRole $role, string $email, ?string $phone = null, bool $active = true): User
    {
        $user = new User([
            'phone'      => $phone,
            'first_name' => 'اسم',
            'last_name'  => 'لقب',
            'birth_date' => '1999-05-15',
            'birth_place' => 'تيارت',
            'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
            'email'      => $email,
            'password'   => 'Password@123',
            'is_active'  => $active,
        ]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function citizen(int $n): User
    {
        return $this->user(UserRole::Citizen, "c{$n}@dourek.test", sprintf('05500000%02d', $n));
    }

    private function slot(int $daysAhead, int $capacity, int $priority): TimeSlot
    {
        return TimeSlot::create([
            'slot_date'         => today()->addDays($daysAhead)->toDateString(),
            'start_time'        => '17:00:00',
            'end_time'          => '17:30:00',
            'capacity'          => $capacity,
            'priority_capacity' => $priority,
        ]);
    }

    private function payload(TimeSlot $slot, bool $student = false): array
    {
        return [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'is_student'    => $student ? '1' : '0',
            'birth_date'    => '2011-05-15',
            'birth_place'   => 'تيارت',
            'address'       => 'حي النصر',
            'time_slot_id'  => $slot->id,
        ];
    }

    private function book(User $user, TimeSlot $slot, bool $student = false): Appointment
    {
        return app(BookingService::class)->book($user, $this->payload($slot, $student));
    }

    private function apiBook(User $user, TimeSlot $slot, bool $student = false)
    {
        Sanctum::actingAs($user);

        return $this->post(
            '/api/citizen/dossiers',
            $this->payload($slot, $student),
            ['Accept' => 'application/json']
        );
    }

    public function test_reserved_seat_blocks_normal_citizens_but_not_students(): void
    {
        $r1 = $this->citizen(1);
        $r2 = $this->citizen(2);
        $s  = $this->citizen(3);
        $r3 = $this->citizen(4);

        $slot = $this->slot(4, 2, 1);

        // مواطن عادي أول: ينجح (المكان العادي الوحيد)
        $this->apiBook($r1, $slot)->assertCreated();

        // مواطن عادي ثانٍ: المتبقي محجوز للتلاميذ
        $this->apiBook($r2, $slot)
            ->assertStatus(422)
            ->assertJsonValidationErrors('time_slot_id');

        // الفترة لا تظهر للمواطن العادي
        Sanctum::actingAs($r2);
        $ids = collect($this->getJson('/api/citizen/slots')->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($slot->id));

        // وتظهر للتلميذ مع المقعد المحجوز له
        Sanctum::actingAs($s);
        $row = collect($this->getJson('/api/citizen/slots?student=1')->assertOk()->json('data'))
            ->firstWhere('id', $slot->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row['priority_left']);

        // التلميذ يحجز
        $this->apiBook($s, $slot, true)->assertCreated();
        $this->assertTrue((bool) Dossier::where('citizen_id', $s->id)->first()->is_student_priority);

        // الفترة امتلأت لأي أحد
        $this->apiBook($r3, $slot)->assertStatus(422);
        $this->apiBook($r3, $slot, true)->assertStatus(422);
    }

    public function test_student_dossier_lists_the_school_certificate_to_bring(): void
    {
        $slot = $this->slot(4, 2, 1);

        $this->apiBook($this->citizen(1), $slot, true)->assertCreated()
            ->assertJsonPath('data.dossier.required_documents.2.kind', 'school_certificate');

        $this->apiBook($this->citizen(2), $slot)->assertCreated()
            ->assertJsonCount(2, 'data.dossier.required_documents');
    }

    public function test_reserved_seats_are_released_to_everyone_within_48_hours(): void
    {
        // فترة غدًا الساعة 17:00: أقل من 48 ساعة، فالحصة محرَّرة
        $slot = $this->slot(1, 2, 1);

        $this->apiBook($this->citizen(1), $slot)->assertCreated();
        $this->apiBook($this->citizen(2), $slot)->assertCreated();
        $this->apiBook($this->citizen(3), $slot)->assertStatus(422);
    }

    public function test_reschedule_uses_the_dossier_flag_not_the_request(): void
    {
        $student = $this->citizen(1);
        $normal  = $this->citizen(2);

        $from = $this->slot(6, 5, 0);
        $to   = $this->slot(5, 1, 1); // مكان واحد وهو محجوز للتلاميذ

        $studentAppt = $this->book($student, $from, true);
        $normalAppt  = $this->book($normal, $from, false);

        // العادي لا يستطيع نقل موعده إلى الفترة المحجوزة، مهما أرسل المتصفح
        try {
            app(BookingService::class)->reschedule($normalAppt, $to->id, $normal);
            $this->fail('كان يجب رفض التأجيل');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('time_slot_id', $e->errors());
        }

        // التلميذ يستطيع (الصفة من ملفه)
        $moved = app(BookingService::class)->reschedule($studentAppt, $to->id, $student);
        $this->assertSame($to->id, $moved->time_slot_id);
    }

    public function test_cleanup_deletes_only_old_read_notifications(): void
    {
        $admin   = $this->user(UserRole::Admin, 'admin@dourek.test');
        $citizen = $this->citizen(1);
        $appt    = $this->book($citizen, $this->slot(5, 3, 0));

        $notify = fn (?string $readAt, string $createdAt) => DB::table('notifications')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'test', 'notifiable_type' => User::class,
            'notifiable_id' => $citizen->id, 'data' => '{}', 'read_at' => $readAt, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $notify(now()->subDays(20), now()->subDays(30)); // مقروء وقديم: يُحذف
        $notify(null, now()->subDays(30));               // غير مقروء: يبقى
        $notify(now(), now()->subDay());                  // حديث: يبقى

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/cleanup?days=7')->assertOk()->assertJsonPath('data.notifications', 1);
        $this->postJson('/api/admin/cleanup', ['days' => 7])->assertOk()->assertJsonPath('data.notifications', 1);

        $this->assertSame(2, DB::table('notifications')->count());
        // الملف والموعد وسجل الحالات (أساس الإحصائيات) لا تُمس
        $this->assertDatabaseHas('dossiers', ['id' => $appt->dossier_id]);
        $this->assertDatabaseHas('appointments', ['id' => $appt->id]);
        $this->assertDatabaseHas('dossier_status_logs', ['dossier_id' => $appt->dossier_id]);
    }

    public function test_citizen_cannot_delete_a_ready_dossier_but_can_delete_a_cancelled_one(): void
    {
        $citizen = $this->citizen(1);
        $dossier = $this->book($citizen, $this->slot(5, 3, 0))->dossier;

        Sanctum::actingAs($citizen);

        $dossier->update(['status' => DossierStatus::Ready]);
        $this->deleteJson("/api/citizen/dossiers/{$dossier->id}")->assertStatus(422);
        $this->assertDatabaseHas('dossiers', ['id' => $dossier->id]);

        $dossier->update(['status' => DossierStatus::Cancelled]);
        $this->deleteJson("/api/citizen/dossiers/{$dossier->id}")->assertOk();
        $this->assertDatabaseMissing('dossiers', ['id' => $dossier->id]);
    }

    public function test_cancelling_a_deposit_appointment_deletes_the_dossier(): void
    {
        $citizen = $this->citizen(1);
        $other   = $this->citizen(2);
        $slot    = $this->slot(5, 3, 0);
        $appt    = $this->book($citizen, $slot);
        $dossier = $appt->dossier;

        // مواطن آخر ينتظر مكانًا في الفترة نفسها
        \App\Models\WaitlistEntry::create(['user_id' => $other->id, 'time_slot_id' => $slot->id, 'status' => 'waiting']);

        Sanctum::actingAs($citizen);
        $this->postJson("/api/citizen/appointments/{$appt->id}/cancel")->assertOk();

        $this->assertDatabaseMissing('dossiers', ['id' => $dossier->id]);
        $this->assertDatabaseMissing('appointments', ['id' => $appt->id]);
        $this->assertDatabaseMissing('dossier_status_logs', ['dossier_id' => $dossier->id]);
        $this->getJson('/api/citizen/dossiers')->assertOk()->assertJsonCount(0, 'data');

        // المكان المحرَّر يُعرض على المنتظر، والمواطن يستطيع الحجز من جديد لنفس الوثيقة
        $this->assertDatabaseHas('waitlist_entries', ['user_id' => $other->id, 'status' => 'offered']);
        $this->assertSame(\App\Enums\DossierStatus::Waiting, $this->book($citizen, $this->slot(6, 3, 0))->dossier->status);
    }

    public function test_agent_with_work_history_cannot_be_deleted_but_a_clean_one_can(): void
    {
        $admin = $this->user(UserRole::Admin, 'admin@dourek.test');
        $busy  = $this->user(UserRole::Agent, 'busy@dourek.test', null, false);
        $clean = $this->user(UserRole::Agent, 'clean@dourek.test', null, false);

        $appt = $this->book($this->citizen(1), $this->slot(5, 3, 0));
        $appt->update(['status' => AppointmentStatus::Attended, 'checked_in_by' => $busy->id]);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/admin/agents/{$busy->id}")->assertStatus(422);
        $this->assertDatabaseHas('users', ['id' => $busy->id]);

        $this->deleteJson("/api/admin/agents/{$clean->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $clean->id]);
    }
}

