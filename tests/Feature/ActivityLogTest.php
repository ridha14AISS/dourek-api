<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

/** كل عملية للعون أو المدير أو النظام تُكتب مرة واحدة في سجل لا يُعدَّل ولا يُحذف */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function staff(UserRole $role, string $email, string $first = 'موظف'): User
    {
        $user = new User(['first_name' => $first, 'last_name' => 'بلدية', 'email' => $email, 'password' => 'Password@123', 'is_active' => true]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    /** ملف جديد لمواطن جديد، موعده بعد $daysAhead أيام */
    private function book(int $daysAhead = 3): Appointment
    {
        $this->seq++;

        $citizen = new User([
            'nin' => sprintf('1000000000000%05d', $this->seq), 'first_name' => 'مواطن', 'last_name' => "رقم {$this->seq}",
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
            'password' => 'Password@123', 'is_active' => true,
        ]);
        $citizen->role = UserRole::Citizen;
        $citizen->save();

        $slot = TimeSlot::firstOrCreate(
            ['slot_date' => today()->addDays($daysAhead)->toDateString(), 'start_time' => '09:00:00'],
            ['end_time' => '09:30:00', 'capacity' => 50]
        );

        return app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'time_slot_id'  => $slot->id,
        ], [
            'birth_certificate'     => UploadedFile::fake()->create('b.pdf', 50, 'application/pdf'),
            'residence_certificate' => UploadedFile::fake()->create('r.pdf', 50, 'application/pdf'),
        ]);
    }

    /** ينقل الموعد إلى فترة اليوم ليصحّ تسجيل الحضور */
    private function moveToToday(Appointment $appointment): void
    {
        $slot = TimeSlot::firstOrCreate(
            ['slot_date' => today()->toDateString(), 'start_time' => '23:00:00'],
            ['end_time' => '23:59:00', 'capacity' => 50]
        );
        $appointment->update(['time_slot_id' => $slot->id]);
    }

    private function only(ActivityAction $action): ActivityLog
    {
        $logs = ActivityLog::where('action', $action->value)->get();
        $this->assertCount(1, $logs, "يُنتظر سطر واحد بالضبط للعملية {$action->value}");

        return $logs->first();
    }

    public function test_booking_and_citizen_actions_write_nothing(): void
    {
        $appointment = $this->book();

        Sanctum::actingAs($appointment->dossier->citizen);
        $this->postJson("/api/citizen/appointments/{$appointment->id}/cancel")->assertOk();

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_review_decisions_are_logged_once_with_the_note(): void
    {
        $agent   = $this->staff(UserRole::Agent, 'a@dourek.test');
        $dossier = $this->book()->dossier;
        $other   = $this->book()->dossier;

        Sanctum::actingAs($agent);

        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", ['decision' => 'approved'])->assertOk();
        // اعتماد مكرر: لا سطر ثانٍ
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", ['decision' => 'approved'])->assertOk();

        $approved = $this->only(ActivityAction::ReviewApproved);
        $this->assertSame($agent->id, $approved->actor_id);
        $this->assertSame('agent', $approved->actor_role);
        $this->assertSame('dossier', $approved->subject_type);
        $this->assertSame($dossier->id, $approved->subject_id);
        $this->assertSame($dossier->receipt_number, $approved->meta['receipt_number']);
        $this->assertSame(substr($dossier->citizen->nin, -4), $approved->meta['nin_last4']);
        $this->assertArrayNotHasKey('nin', $approved->meta);
        $this->assertNotNull($approved->ip_address);

        $this->postJson("/api/agent/dossiers/{$other->id}/review", ['decision' => 'needs_correction', 'note' => 'شهادة الإقامة غير واضحة'])->assertOk();
        $this->assertSame('شهادة الإقامة غير واضحة', $this->only(ActivityAction::CorrectionRequested)->note);

        // تعديل الملاحظة لا يُحسب طلب تصحيح ثانيًا
        $this->postJson("/api/agent/dossiers/{$other->id}/review", ['decision' => 'needs_correction', 'note' => 'شهادة الإقامة وشهادة الميلاد'])->assertOk();
        $this->only(ActivityAction::CorrectionRequested);
        $this->assertSame('شهادة الإقامة وشهادة الميلاد', $this->only(ActivityAction::CorrectionNoteEdited)->note);
    }

    public function test_check_in_processing_ready_and_rejection_are_logged(): void
    {
        $agent = $this->staff(UserRole::Agent, 'a@dourek.test');
        Sanctum::actingAs($agent);

        // حضور بالمسح ثم معالجة ثم جاهز
        $first = $this->book();
        $this->moveToToday($first);
        $this->postJson('/api/agent/check-in', ['qr_token' => $first->qr_token])->assertOk();

        $checkIn = $this->only(ActivityAction::CheckedIn);
        $this->assertSame('dossier', $checkIn->subject_type);
        $this->assertSame($first->dossier_id, $checkIn->subject_id);
        $this->assertSame('waiting', $checkIn->old_status);
        $this->assertSame('received', $checkIn->new_status);
        $this->assertSame('scan', $checkIn->meta['method']);
        $this->assertSame($first->id, $checkIn->meta['appointment_id']);

        $this->patchJson("/api/agent/dossiers/{$first->dossier_id}/status", ['status' => 'processing'])->assertOk();
        $this->patchJson("/api/agent/dossiers/{$first->dossier_id}/status", ['status' => 'ready'])->assertOk();

        $this->assertSame('received', $this->only(ActivityAction::ProcessingStarted)->old_status);
        $ready = $this->only(ActivityAction::DossierReady);
        $this->assertSame(['processing', 'ready'], [$ready->old_status, $ready->new_status]);

        // حضور يدوي ثم رفض نهائي: السبب إجباري ويُحفظ
        $second = $this->book();
        $this->moveToToday($second);
        $this->postJson('/api/agent/check-in', ['qr_token' => $second->qr_token, 'method' => 'manual'])->assertOk();
        $this->assertSame('manual', ActivityLog::where('action', 'checked_in')->latest('id')->first()->meta['method']);

        $this->patchJson("/api/agent/dossiers/{$second->dossier_id}/status", ['status' => 'rejected'])
            ->assertStatus(422)->assertJsonValidationErrors('rejection_reason');
        $this->assertSame(0, ActivityLog::where('action', 'dossier_rejected')->count());

        $this->patchJson("/api/agent/dossiers/{$second->dossier_id}/status", ['status' => 'rejected', 'rejection_reason' => 'الصورة لا تطابق صاحب الملف'])->assertOk();
        $rejected = $this->only(ActivityAction::DossierRejected);
        $this->assertSame('الصورة لا تطابق صاحب الملف', $rejected->note);
        $this->assertSame('rejected', $rejected->new_status);
    }

    public function test_admin_work_inside_the_agent_space_is_logged_as_admin(): void
    {
        $admin   = $this->staff(UserRole::Admin, 'admin@dourek.test');
        $dossier = $this->book()->dossier;

        Sanctum::actingAs($admin);
        $this->postJson("/api/agent/dossiers/{$dossier->id}/review", ['decision' => 'approved'])->assertOk();

        $log = $this->only(ActivityAction::ReviewApproved);
        $this->assertSame('admin', $log->actor_role);
        $this->assertSame($admin->id, $log->actor_id);
    }

    public function test_agent_account_management_is_logged(): void
    {
        $admin = $this->staff(UserRole::Admin, 'admin@dourek.test');
        Sanctum::actingAs($admin);

        $id = $this->postJson('/api/admin/agents', [
            'first_name' => 'سمير', 'last_name' => 'قادري', 'email' => 'samir@dourek.test', 'password' => 'Password@123',
        ])->assertCreated()->json('data.id');

        $created = $this->only(ActivityAction::AgentCreated);
        $this->assertSame(['user', $id], [$created->subject_type, $created->subject_id]);
        $this->assertSame('سمير قادري', $created->meta['subject_name']);

        $this->patchJson("/api/admin/agents/{$id}", ['is_active' => false])->assertOk();
        $this->only(ActivityAction::AgentSuspended);

        $this->patchJson("/api/admin/agents/{$id}", ['is_active' => true])->assertOk();
        $this->only(ActivityAction::AgentReactivated);

        $this->postJson("/api/admin/agents/{$id}/password", ['password' => 'NewPass@123'])->assertOk();
        $reset = $this->only(ActivityAction::AgentPasswordReset);
        $this->assertStringNotContainsString('NewPass', json_encode($reset->getAttributes()));

        $this->patchJson("/api/admin/agents/{$id}", ['is_active' => false])->assertOk();
        $this->deleteJson("/api/admin/agents/{$id}")->assertOk();
        $this->only(ActivityAction::AgentDeleted);

        // السجل يبقى بعد حذف الحساب
        $this->assertSame(2, ActivityLog::where('action', 'agent_suspended')->count());
        $this->assertSame(6, ActivityLog::where('subject_type', 'user')->where('subject_id', $id)->count());
    }

    public function test_day_closure_reopening_and_slot_changes_are_logged_once_per_operation(): void
    {
        $admin = $this->staff(UserRole::Admin, 'admin@dourek.test');
        $a1    = $this->book(4);
        $this->book(4);

        Sanctum::actingAs($admin);
        $date = today()->addDays(4)->toDateString();

        $dayId = $this->postJson('/api/admin/closed-days', ['date' => $date, 'reason' => 'عطل تقني', 'cancel_appointments' => true])
            ->assertCreated()->json('data.id');

        // سطر واحد للإغلاق مهما كان عدد المواعيد الملغاة
        $closed = $this->only(ActivityAction::DayClosed);
        $this->assertSame('عطل تقني', $closed->note);
        $this->assertSame($date, $closed->meta['date']);
        $this->assertSame(2, $closed->meta['cancelled_appointments']);
        $this->assertSame(DossierStatus::Cancelled, $a1->dossier->fresh()->status);
        $this->assertSame(1, ActivityLog::count());

        $this->deleteJson("/api/admin/closed-days/{$dayId}")->assertOk();
        $this->only(ActivityAction::DayReopened);

        // توليد بالجملة = سطر واحد
        $from = today()->addDays(10)->toDateString();
        $this->postJson('/api/admin/slots', [
            'date_from' => $from, 'date_to' => $from, 'start_time' => '08:00', 'end_time' => '10:00',
            'slot_minutes' => 30, 'capacity' => 4, 'skip_days' => [],
        ])->assertCreated();
        $generated = $this->only(ActivityAction::SlotsGenerated);
        $this->assertSame(4, $generated->meta['created']);

        $slot = TimeSlot::where('slot_date', $from)->first();
        $this->patchJson("/api/admin/slots/{$slot->id}", ['capacity' => 9])->assertOk();
        $updated = $this->only(ActivityAction::SlotUpdated);
        $this->assertSame([4, 9], [$updated->meta['old_capacity'], $updated->meta['new_capacity']]);

        $this->deleteJson("/api/admin/slots/{$slot->id}")->assertOk();
        $this->only(ActivityAction::SlotDeleted);
    }

    public function test_absence_reversal_and_birth_correction_are_logged(): void
    {
        $agent       = $this->staff(UserRole::Agent, 'a@dourek.test');
        $appointment = $this->book();

        $past = TimeSlot::create(['slot_date' => today()->subDay()->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);
        $appointment->update(['time_slot_id' => $past->id]);
        $this->artisan('appointments:mark-absent')->assertSuccessful();

        Sanctum::actingAs($agent);
        $this->postJson("/api/agent/appointments/{$appointment->id}/revert-absence", ['mode' => 'attended', 'reason' => 'حضر فعلًا وأخطأنا في الوسم'])->assertOk();

        $reverted = $this->only(ActivityAction::AbsenceReverted);
        $this->assertSame('حضر فعلًا وأخطأنا في الوسم', $reverted->note);
        $this->assertSame('attended', $reverted->meta['mode']);
        $this->assertSame(['absent', 'received'], [$reverted->old_status, $reverted->new_status]);
        // إلغاء الغياب لا يُحسب تسجيل حضور ثانيًا
        $this->assertSame(0, ActivityLog::where('action', 'checked_in')->count());

        $this->patchJson("/api/agent/dossiers/{$appointment->dossier_id}/citizen-birth", ['birth_date' => '1999-06-15'])->assertOk();
        $birth = $this->only(ActivityAction::BirthDateCorrected);
        $this->assertSame(['1999-05-15', '1999-06-15'], [$birth->meta['old_birth_date'], $birth->meta['new_birth_date']]);
    }

    public function test_automatic_operations_are_logged_as_system(): void
    {
        $agent = $this->staff(UserRole::Agent, 'a@dourek.test');

        // غياب آلي
        $missed = $this->book();
        $past   = TimeSlot::create(['slot_date' => today()->subDay()->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);
        $missed->update(['time_slot_id' => $past->id]);

        // تذكير 24 ساعة
        $target   = now()->addHours(24);
        $reminded = $this->book();
        $soon     = TimeSlot::create(['slot_date' => $target->toDateString(), 'start_time' => $target->format('H:i:s'), 'end_time' => $target->copy()->addMinutes(30)->format('H:i:s'), 'capacity' => 5]);
        $reminded->update(['time_slot_id' => $soon->id]);

        // حتى لو كان عون مسجّلًا في الجلسة، الأمر المجدول يُسجَّل باسم النظام
        Sanctum::actingAs($agent);
        $this->artisan('appointments:mark-absent')->assertSuccessful();
        $this->artisan('appointments:send-reminders')->assertSuccessful();

        $absent = $this->only(ActivityAction::MarkedAbsent);
        $this->assertNull($absent->actor_id);
        $this->assertSame('system', $absent->actor_role);
        $this->assertNull($absent->ip_address);
        $this->assertSame(['waiting', 'absent'], [$absent->old_status, $absent->new_status]);

        $reminder = $this->only(ActivityAction::ReminderSent);
        $this->assertSame('system', $reminder->actor_role);
        $this->assertSame('24h', $reminder->meta['window']);

        // لا تدخل في إحصائيات أي عون
        $admin = $this->staff(UserRole::Admin, 'admin@dourek.test');
        Sanctum::actingAs($admin);
        $rows = $this->getJson('/api/admin/activity/summary?period=today')->assertOk()->json('data');
        $this->assertSame([0], array_values(array_unique(array_column($rows, 'total'))));
    }

    public function test_the_log_cannot_be_updated_or_deleted(): void
    {
        $log = app(ActivityLogger::class)->asSystem(
            fn () => app(ActivityLogger::class)->log(ActivityAction::ReminderSent, null, ['note' => 'أصلي'])
        );

        $attempts = [
            fn () => $log->update(['note' => 'مزوّر']),
            fn () => $log->forceFill(['note' => 'مزوّر'])->save(),
            fn () => $log->delete(),
            fn () => ActivityLog::where('id', $log->id)->update(['note' => 'مزوّر']),
            fn () => ActivityLog::where('id', $log->id)->delete(),
            fn () => ActivityLog::query()->delete(),
            fn () => ActivityLog::destroy($log->id),
        ];

        foreach ($attempts as $i => $attempt) {
            try {
                $attempt();
                $this->fail("المحاولة رقم {$i} لم تُرفض.");
            } catch (LogicException) {
                // متوقع
            }
        }

        $this->assertSame('أصلي', ActivityLog::findOrFail($log->id)->note);
        $this->assertSame(1, ActivityLog::count());
    }

    public function test_database_triggers_reject_update_and_delete_when_installed(): void
    {
        $log = app(ActivityLogger::class)->asSystem(
            fn () => app(ActivityLogger::class)->log(ActivityAction::ReminderSent, null, ['note' => 'أصلي'])
        );

        // الـ DDL يُنهي معاملة الاختبار ضمنيًا في MySQL، فننظّف يدويًا في النهاية
        $this->artisan('activity:protect')->assertSuccessful();

        try {
            foreach (['update activity_logs set note = "x" where id = ?', 'delete from activity_logs where id = ?'] as $sql) {
                try {
                    DB::statement($sql, [$log->id]);
                    $this->fail('قاعدة البيانات قبلت: '.$sql);
                } catch (\Illuminate\Database\QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage());
                }
            }

            $this->assertSame('أصلي', DB::table('activity_logs')->where('id', $log->id)->value('note'));
        } finally {
            $this->artisan('activity:protect', ['--remove' => true])->assertSuccessful();
            DB::table('activity_logs')->delete();
        }
    }

    public function test_there_is_no_route_that_writes_to_the_log(): void
    {
        $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'activity'));

        $this->assertGreaterThan(0, $routes->count());

        foreach ($routes as $route) {
            $this->assertEmpty(
                array_diff($route->methods(), ['GET', 'HEAD']),
                "المسار {$route->uri()} يقبل غير القراءة."
            );
        }
    }
}
