<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhone;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/** إشعار تجريبي يصل إلى الهاتف فقط (لا يُحفظ في قائمة إشعارات التطبيق) */
class TestPush extends Notification
{
    use PushesToPhone;

    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type'    => 'push_test',
            'title'   => 'دورك: الإشعارات تعمل ✓',
            'message' => 'ستصلك هنا تذكيرات مواعيدك وخبر جهوزية وثيقتك.',
        ];
    }
}
