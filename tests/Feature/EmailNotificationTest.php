<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Jobs\SendNotificationEmail;
use App\Mail\NotificationEmail;
use App\Models\TimeSlot;
use App\Models\User;
use App\Notifications\Channels\QueuedMailChannel;
use App\Notifications\DossierStatusChanged;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** البريد الاختياري للمواطن ونسخ الإشعارات إلى بريده */
class EmailNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function registration(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'رضا', 'last_name' => 'عيساني', 'birth_date' => '1995-04-12',
            'wilaya_code' => '14', 'commune_id' => 483, 'phone' => '0661234567',
            'password' => 'Secret@123', 'password_confirmation' => 'Secret@123',
        ], $overrides);
    }

    private function citizen(?string $email = 'ridha@gmail.com'): User
    {
        $user = new User([
            'first_name' => 'رضا', 'last_name' => 'عيساني', 'phone' => '0550000001', 'email' => $email,
            'password' => 'Password@123', 'is_active' => true,
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
        ]);
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function readyNotification(User $citizen): DossierStatusChanged
    {
        $slot = TimeSlot::create(['slot_date' => today()->addDays(3)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);
        $appt = app(BookingService::class)->book($citizen, ['document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id]);
        $appt->update(['status' => AppointmentStatus::Attended]);
        $appt->dossier->update(['status' => DossierStatus::Ready]);

        return new DossierStatusChanged($appt->dossier->fresh(), DossierStatus::Processing, DossierStatus::Ready);
    }

    public function test_email_is_optional_at_signup_normalized_and_unique(): void
    {
        $this->postJson('/api/register', $this->registration())->assertCreated()->assertJsonPath('user.email', null);

        $this->postJson('/api/register', $this->registration(['phone' => '0661234568', 'email' => 'not-an-email']))
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->postJson('/api/register', $this->registration(['phone' => '0661234569', 'email' => '  Salma.B@Gmail.com ']))
            ->assertCreated()->assertJsonPath('user.email', 'salma.b@gmail.com');

        $this->postJson('/api/register', $this->registration(['phone' => '0661234570', 'email' => 'salma.b@gmail.com']))
            ->assertStatus(422)->assertJsonValidationErrors('email');

        // من أضاف بريده يستطيع الدخول به أيضًا
        $this->postJson('/api/login', ['login' => 'SALMA.B@gmail.com', 'password' => 'Secret@123'])->assertOk();
    }

    public function test_citizen_adds_changes_and_removes_email_in_profile(): void
    {
        $citizen = $this->citizen(null);
        Sanctum::actingAs($citizen);

        $this->patchJson('/api/citizen/profile', ['email' => 'Ridha@Gmail.com'])->assertOk()->assertJsonPath('data.email', 'ridha@gmail.com');
        $this->patchJson('/api/citizen/profile', ['email' => ''])->assertOk()->assertJsonPath('data.email', null);
        $this->patchJson('/api/citizen/profile', ['email' => 'bad@'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_notifications_are_copied_to_email_only_when_enabled_and_provided(): void
    {
        $citizen = $this->citizen();
        $notification = $this->readyNotification($citizen);

        config(['notifications.email' => false]);
        $this->assertNotContains(QueuedMailChannel::class, $notification->via($citizen));

        config(['notifications.email' => true]);
        $this->assertContains(QueuedMailChannel::class, $notification->via($citizen));

        $citizen->update(['email' => null]);
        $this->assertNotContains(QueuedMailChannel::class, $notification->via($citizen->fresh()));
    }

    public function test_email_is_queued_with_the_notification_text_and_sent_in_arabic(): void
    {
        config(['notifications.email' => true, 'notifications.frontend_url' => 'https://dourek.example']);
        Queue::fake();
        $citizen = $this->citizen();
        $notification = $this->readyNotification($citizen);

        $citizen->notify($notification);

        // داخل التطبيق فورًا، والبريد في الطابور
        $this->assertSame('dossier_ready', $citizen->notifications()->first()->data['type']);
        Queue::assertPushed(SendNotificationEmail::class, function ($job) use ($notification, $citizen) {
            return $job->email === 'ridha@gmail.com'
                && $job->title === 'وثيقتك جاهزة للاستلام ✓'
                && str_contains($job->body, 'جواز السفر')
                && str_starts_with($job->url, 'https://dourek.example/citizen/book?kind=pickup&dossier=');
        });

        // تنفيذ المهمة: رسالة عربية بزر يفتح الصفحة
        Mail::fake();
        (new SendNotificationEmail('ridha@gmail.com', 'رضا', 'وثيقتك جاهزة للاستلام ✓', 'نص الإشعار', 'https://dourek.example/citizen'))->handle();
        Mail::assertSent(NotificationEmail::class, function (NotificationEmail $mail) {
            $html = $mail->render();

            return $mail->hasTo('ridha@gmail.com')
                && $mail->envelope()->subject === 'دورك: وثيقتك جاهزة للاستلام ✓'
                && str_contains($html, 'dir="rtl"')
                && str_contains($html, 'https://dourek.example/citizen')
                && str_contains($html, 'احذف بريدك');
        });
    }
}
