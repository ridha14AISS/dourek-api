<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierDocument;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

    private function user(UserRole $role, string $email, ?string $nin = null, bool $active = true): User
    {
        $user = new User([
            'nin'        => $nin,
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
        return $this->user(UserRole::Citizen, "c{$n}@dourek.test", '10000000000000000' . $n);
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

    private function files(bool $student = false): array
    {
        $kinds = ['birth_certificate', 'residence_certificate'];
        if ($student) {
            $kinds[] = 'school_certificate';
        }

        $files = [];
        foreach ($kinds as $kind) {
            $files[$kind] = UploadedFile::fake()->create("{$kind}.pdf", 50, 'application/pdf');
        }

        return $files;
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
        return app(BookingService::class)->book(
            $user,
            $this->payload($slot, $student),
            $this->files($student)
        );
    }

    private function apiBook(User $user, TimeSlot $slot, bool $student = false)
    {
        Sanctum::actingAs($user);

        return $this->post(
            '/api/citizen/dossiers',
            array_merge($this->payload($slot, $student), ['documents' => $this->files($student)]),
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

    public function test_student_without_school_certificate_is_rejected(): void
    {
        $slot = $this->slot(4, 2, 1);

        Sanctum::actingAs($this->citizen(1));
        $this->post(
            '/api/citizen/dossiers',
            array_merge($this->payload($slot, true), ['documents' => $this->files(false)]),
            ['Accept' => 'application/json']
        )->assertStatus(422)->assertJsonValidationErrors('documents.school_certificate');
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

    public function test_cleanup_deletes_only_uploaded_documents_and_keeps_statistics_rows(): void
    {
        $admin = $this->user(UserRole::Admin, 'admin@dourek.test');
        $appt  = $this->book($this->citizen(1), $this->slot(5, 3, 0));
        $dossier = $appt->dossier;

        $paths = $dossier->documents->pluck('path')->all();
        $this->assertNotEmpty($paths);
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }

        $dossier->update(['status' => DossierStatus::Ready]);
        DB::table('dossiers')->where('id', $dossier->id)->update(['updated_at' => now()->subDays(30)]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/cleanup', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('data.dossiers', 1)
            ->assertJsonPath('data.documents', count($paths));

        // الصفوف التي تقوم عليها الإحصائيات بقيت
        $this->assertDatabaseHas('dossiers', ['id' => $dossier->id]);
        $this->assertDatabaseHas('appointments', ['id' => $appt->id]);
        $this->assertDatabaseHas('dossier_status_logs', ['dossier_id' => $dossier->id]);

        // والوثائق ذهبت من القاعدة والقرص
        $this->assertSame(0, DossierDocument::where('dossier_id', $dossier->id)->count());
        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
    }

    public function test_cleanup_does_not_crash_when_a_file_is_already_missing(): void
    {
        $admin   = $this->user(UserRole::Admin, 'admin@dourek.test');
        $dossier = $this->book($this->citizen(1), $this->slot(5, 3, 0))->dossier;

        Storage::disk('local')->delete($dossier->documents->first()->path);

        $dossier->update(['status' => DossierStatus::Rejected]);
        DB::table('dossiers')->where('id', $dossier->id)->update(['updated_at' => now()->subDays(30)]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/cleanup', ['days' => 7])->assertOk();
        $this->assertSame(0, DossierDocument::where('dossier_id', $dossier->id)->count());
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

