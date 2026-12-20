<?php

namespace App\Notifications\Channels;

use App\Jobs\SendNotificationEmail;
use App\Notifications\Concerns\PushesToPhone;
use Illuminate\Notifications\Notification;

/**
 * قناة بريد خفيفة: تُعدّ نص الرسالة فورًا (الملف قد يُحذف بعد لحظة، مثل إلغاء موعد الإيداع)
 * ثم تضع إرسالها في طابور المهام، فلا ينتظر الطلب خادم البريد ولا يفشل إن تعثّر.
 */
class QueuedMailChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $email = $notifiable->email ?? null;
        if (! $email || ! method_exists($notification, 'toArray')) {
            return;
        }

        $data = $notification->toArray($notifiable);

        SendNotificationEmail::dispatch(
            $email,
            (string) ($notifiable->first_name ?? ''),
            (string) ($data['title'] ?? 'دورك'),
            (string) ($data['message'] ?? ''),
            config('notifications.frontend_url').PushesToPhone::openUrl($data),
        );
    }
}
