<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Notifications\DossierStatusChanged;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** الوثيقة تصبح جاهزة تلقائيًا بعد 15 يومًا من إيداع الملف، ويُشعَر المواطن لاستلامها */
class AutoReadyTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /** ملف أُودع عند الشباك منذ $daysAgo يومًا، وحالته $status */
    private function depositedDossier(int $daysAgo, DossierStatus $status = DossierStatus::Received): Dossier
    {
        $this->seq++;

        $citizen = new User([
            'first_name' => 'مواطن', 'last_name' => "رقم {$this->seq}",
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
            'phone' => sprintf('05500%05d', $this->seq), 'password' => 'Password@123', 'is_active' => true,
        ]);
        $citizen->role = UserRole::Citizen;
        $citizen->save();

        $appointment = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::IdentityCard->value,
            'reason'        => RequestReason::FirstTime->value,
            'time_slot_id'  => TimeSlot::firstOrCreate(
                ['slot_date' => today()->addDays(2)->toDateString(), 'start_time' => '08:00:00'],
                ['end_time' => '08:30:00', 'capacity' => 50]
            )->id,
        ]);

        $appointment->update(['status' => AppointmentStatus::Attended, 'checked_in_at' => now()->subDays($daysAgo)]);
        $appointment->dossier->update(['status' => $status]);

        return $appointment->dossier->fresh();
    }

    public function test_document_becomes_ready_after_15_days_and_citizen_is_notified(): void
    {
        Notification::fake();

        $due        = $this->depositedDossier(15);
        $processing = $this->depositedDossier(20, DossierStatus::Processing);
        $recent     = $this->depositedDossier(14);
        $rejected   = $this->depositedDossier(30, DossierStatus::Rejected);
        $waiting    = $this->depositedDossier(30, DossierStatus::Waiting); // لم يُسجَّل إيداعه فعليًا

        $this->artisan('dossiers:auto-ready')->assertSuccessful();

        $this->assertSame(DossierStatus::Ready, $due->fresh()->status);
        $this->assertSame(DossierStatus::Ready, $processing->fresh()->status);
        $this->assertSame(DossierStatus::Received, $recent->fresh()->status);
        $this->assertSame(DossierStatus::Rejected, $rejected->fresh()->status);
        $this->assertSame(DossierStatus::Waiting, $waiting->fresh()->status);

        Notification::assertSentTo($due->citizen, DossierStatusChanged::class,
            fn ($n, $channels, $notifiable) => $n->toArray($notifiable)['type'] === 'dossier_ready');
        Notification::assertSentTo($processing->citizen, DossierStatusChanged::class);
        Notification::assertNotSentTo($recent->citizen, DossierStatusChanged::class);
        Notification::assertNotSentTo($rejected->citizen, DossierStatusChanged::class);

        // سجل الحالة وسجل النشاط يذكران أن الجهوزية تلقائية (من النظام لا من عون)
        $log = $due->logs()->where('to_status', 'ready')->firstOrFail();
        $this->assertNull($log->changed_by);
        $this->assertStringContainsString('تلقائيًا', $log->note);
        $this->assertTrue(ActivityLog::where('action', ActivityAction::DossierReady->value)->whereNull('actor_id')->where('actor_role', 'system')->exists());

        // تشغيل ثانٍ لا يكرر الإشعار
        $this->artisan('dossiers:auto-ready')->assertSuccessful();
        Notification::assertSentToTimes($due->citizen, DossierStatusChanged::class, 1);
    }

    public function test_citizen_sees_expected_ready_date_and_can_book_pickup_once_ready(): void
    {
        $dossier = $this->depositedDossier(3);
        Sanctum::actingAs($dossier->citizen);

        $this->getJson('/api/citizen/dossiers')
            ->assertOk()
            ->assertJsonPath('data.0.expected_ready_on', now()->subDays(3)->addDays(15)->toDateString())
            ->assertJsonPath('data.0.can_book_pickup', false);

        $this->travel(13)->days();
        $this->artisan('dossiers:auto-ready');

        $this->getJson('/api/citizen/dossiers')
            ->assertJsonPath('data.0.status.value', 'ready')
            ->assertJsonPath('data.0.expected_ready_on', null)
            ->assertJsonPath('data.0.can_book_pickup', true);
    }

    public function test_ready_delay_is_configurable(): void
    {
        config(['appointments.ready_after_days' => 7]);
        $dossier = $this->depositedDossier(8);

        $this->artisan('dossiers:auto-ready');

        $this->assertSame(DossierStatus::Ready, $dossier->fresh()->status);
    }
}
