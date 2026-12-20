<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Enums\UserRole;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Notifications\DossierStatusChanged;
use App\Notifications\TestPush;
use App\Services\BookingService;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\WebPush;
use Mockery;
use NotificationChannels\WebPush\ReportHandler;
use NotificationChannels\WebPush\WebPushChannel;
use Tests\TestCase;

/** إشعارات الهاتف (Web Push) للمواطن */
class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/device-one';

    protected function setUp(): void
    {
        parent::setUp();
        config(['webpush.vapid.public_key' => 'BPublicKeyForTests', 'webpush.vapid.private_key' => 'private-key-for-tests']);
    }

    private function citizen(string $phone = '0550000001'): User
    {
        $user = new User([
            'first_name' => 'مواطن', 'last_name' => 'تجريبي', 'phone' => $phone, 'password' => 'Password@123', 'is_active' => true,
            'birth_date' => '1999-05-15', 'wilaya_code' => '14', 'commune_id' => 483, 'wilaya_name' => 'تيارت', 'commune_name' => 'تيارت',
        ]);
        $user->role = UserRole::Citizen;
        $user->save();

        return $user;
    }

    private function subscription(string $endpoint = self::ENDPOINT): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', 'auth' => 'tBHItJI5svbpez7KI4CCXg'], 'contentEncoding' => 'aes128gcm'];
    }

    private function readyDossier(User $citizen): Dossier
    {
        $slot = TimeSlot::create(['slot_date' => today()->addDays(3)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'capacity' => 5]);
        $appt = app(BookingService::class)->book($citizen, [
            'document_type' => DocumentType::Passport->value, 'reason' => RequestReason::Renewal->value, 'time_slot_id' => $slot->id,
        ]);
        $appt->update(['status' => AppointmentStatus::Attended, 'checked_in_at' => now()]);
        $appt->dossier->update(['status' => DossierStatus::Ready]);

        return $appt->dossier->fresh();
    }

    public function test_citizen_registers_and_removes_a_device(): void
    {
        $citizen = $this->citizen();
        Sanctum::actingAs($citizen);

        $this->getJson('/api/citizen/push')->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('public_key', 'BPublicKeyForTests')
            ->assertJsonPath('devices', 0);

        // رابط غير https يُرفض
        $this->postJson('/api/citizen/push/subscriptions', $this->subscription('http://example.com/x'))
            ->assertStatus(422)->assertJsonValidationErrors('endpoint');

        $this->postJson('/api/citizen/push/subscriptions', $this->subscription())->assertCreated();
        $this->postJson('/api/citizen/push/subscriptions', $this->subscription())->assertCreated(); // نفس الجهاز: لا تكرار
        $this->assertSame(1, $citizen->pushSubscriptions()->count());

        $this->deleteJson('/api/citizen/push/subscriptions', ['endpoint' => self::ENDPOINT])->assertOk();
        $this->assertSame(0, $citizen->pushSubscriptions()->count());
    }

    public function test_a_device_belongs_to_the_last_account_that_subscribed_it_and_logout_releases_it(): void
    {
        $first = $this->citizen('0550000001');
        $second = $this->citizen('0550000002');

        Sanctum::actingAs($first);
        $this->postJson('/api/citizen/push/subscriptions', $this->subscription())->assertCreated();

        // نفس الهاتف يدخل منه مواطن آخر ويفعّل الإشعارات: لا يستقبل إشعارات الأول بعد الآن
        Sanctum::actingAs($second);
        $this->postJson('/api/citizen/push/subscriptions', $this->subscription())->assertCreated();
        $this->assertSame(0, $first->pushSubscriptions()->count());
        $this->assertSame(1, $second->pushSubscriptions()->count());

        // الخروج يحرّر الجهاز
        $token = $second->createToken('auth')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/logout', ['push_endpoint' => self::ENDPOINT])->assertOk();
        $this->assertSame(0, $second->pushSubscriptions()->count());
    }

    public function test_notifications_go_to_the_phone_only_for_a_subscribed_citizen(): void
    {
        $citizen = $this->citizen();
        $dossier = $this->readyDossier($citizen);
        $notification = new DossierStatusChanged($dossier, DossierStatus::Processing, DossierStatus::Ready);

        $this->assertSame(['database'], $notification->via($citizen));

        $citizen->updatePushSubscription(self::ENDPOINT, 'key', 'token', 'aes128gcm');
        $this->assertSame(['database', WebPushChannel::class], $notification->via($citizen));

        // بلا مفاتيح VAPID على الخادم: داخل التطبيق فقط
        config(['webpush.vapid.private_key' => null]);
        $this->assertSame(['database'], $notification->via($citizen));
    }

    public function test_phone_message_uses_the_notification_text_and_opens_the_pickup_booking(): void
    {
        $citizen = $this->citizen();
        $dossier = $this->readyDossier($citizen);

        $message = (new DossierStatusChanged($dossier, DossierStatus::Processing, DossierStatus::Ready))
            ->toWebPush($citizen, new TestPush)->toArray();

        $this->assertSame('وثيقتك جاهزة للاستلام ✓', $message['title']);
        $this->assertStringContainsString($dossier->receipt_number, $message['body']);
        $this->assertSame('rtl', $message['dir']);
        $this->assertSame("/citizen/book?kind=pickup&dossier={$dossier->id}", $message['data']['url']);
    }

    public function test_sending_delivers_to_each_device_and_drops_expired_ones(): void
    {
        $citizen = $this->citizen();
        $dossier = $this->readyDossier($citizen);
        $citizen->updatePushSubscription(self::ENDPOINT, 'key', 'token', 'aes128gcm');
        $citizen->updatePushSubscription('https://fcm.googleapis.com/fcm/send/gone', 'key', 'token', 'aes128gcm');

        $push = Mockery::mock(WebPush::class);
        $push->shouldReceive('queueNotification')->twice()
            ->withArgs(fn ($sub, $payload) => json_decode($payload, true)['title'] === 'وثيقتك جاهزة للاستلام ✓');
        $push->shouldReceive('flush')->once()->andReturnUsing(function () {
            yield new MessageSentReport(new PsrRequest('POST', self::ENDPOINT), new PsrResponse(201), true);
            yield new MessageSentReport(new PsrRequest('POST', 'https://fcm.googleapis.com/fcm/send/gone'), new PsrResponse(410), false, 'Gone');
        });
        // الحزمة تبني عميل الدفع بربط سياقي، فنربط القناة نفسها بعميل وهمي
        $this->app->instance(WebPushChannel::class, new WebPushChannel($push, $this->app->make(ReportHandler::class)));

        $citizen->notify(new DossierStatusChanged($dossier, DossierStatus::Processing, DossierStatus::Ready));

        // الإشعار محفوظ داخل التطبيق، والجهاز المنتهي اشتراكه حُذف
        $this->assertSame('dossier_ready', $citizen->notifications()->first()->data['type']);
        $this->assertSame([self::ENDPOINT], $citizen->pushSubscriptions()->pluck('endpoint')->all());
    }

    public function test_test_push_requires_a_subscribed_device(): void
    {
        Notification::fake();
        $citizen = $this->citizen();
        Sanctum::actingAs($citizen);

        $this->postJson('/api/citizen/push/test')->assertStatus(422)->assertJsonValidationErrors('push');

        $this->postJson('/api/citizen/push/subscriptions', $this->subscription())->assertCreated();
        $this->postJson('/api/citizen/push/test')->assertOk();
        Notification::assertSentTo($citizen, TestPush::class, fn ($n, $channels) => $channels === [WebPushChannel::class]);
    }

    public function test_push_endpoints_are_for_citizens_only(): void
    {
        $agent = new User(['first_name' => 'عون', 'last_name' => 'الشباك', 'email' => 'agent@dourek.test', 'password' => 'Password@123', 'is_active' => true]);
        $agent->role = UserRole::Agent;
        $agent->save();
        Sanctum::actingAs($agent);

        $this->getJson('/api/citizen/push')->assertForbidden();
    }
}
