<?php

namespace App\Notifications\Concerns;

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\Channels\QueuedMailChannel;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * يرسل إشعار المواطن إلى هاتفه أيضًا (Web Push) إذا فعّل الإشعارات على جهاز واحد على الأقل،
 * وإلى بريده (عبر طابور المهام) إذا أضاف بريدًا وكانت إشعارات البريد مفعّلة على الخادم.
 * الإشعار داخل التطبيق (database) يبقى دائمًا: الهاتف إضافة لا بديل، لأن وصول Web Push غير مضمون.
 * نص الإشعار على الهاتف هو نفسه title و message من toArray().
 */
trait PushesToPhone
{
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (self::pushEnabledFor($notifiable)) {
            $channels[] = WebPushChannel::class;
        }
        if (self::emailEnabledFor($notifiable)) {
            $channels[] = QueuedMailChannel::class; // نسخة بريدية عبر الطابور
        }

        return $channels;
    }

    /** إشعارات البريد مفعّلة على الخادم + مواطن أضاف بريده */
    public static function emailEnabledFor(object $notifiable): bool
    {
        return (bool) config('notifications.email')
            && $notifiable instanceof User
            && $notifiable->role === UserRole::Citizen
            && filled($notifiable->email);
    }

    public static function pushConfigured(): bool
    {
        return filled(config('webpush.vapid.public_key')) && filled(config('webpush.vapid.private_key'));
    }

    /** مفاتيح VAPID مضبوطة + مواطن + له جهاز مشترك (استعلام واحد على فهرس subscribable) */
    public static function pushEnabledFor(object $notifiable): bool
    {
        return self::pushConfigured()
            && $notifiable instanceof User
            && $notifiable->role === UserRole::Citizen
            && $notifiable->pushSubscriptions()->exists();
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $data = $this->toArray($notifiable);

        return (new WebPushMessage)
            ->title((string) ($data['title'] ?? 'دورك'))
            ->body((string) ($data['message'] ?? ''))
            ->icon('/icon-192.png')
            ->dir('rtl')
            ->lang('ar')
            // إشعار جديد لنفس الموعد/الملف يحلّ محل القديم بدل أن يتراكم
            ->tag(($data['type'] ?? 'dourek').'-'.($data['appointment_id'] ?? $data['dossier_id'] ?? 'x'))
            ->renotify()
            ->data(['url' => self::openUrl($data)])
            ->options(['TTL' => 3 * 24 * 3600, 'urgency' => 'high']);
    }

    /** الصفحة التي تُفتح عند الضغط على الإشعار (مسار داخل الواجهة) */
    public static function openUrl(array $data): string
    {
        return match ($data['action'] ?? null) {
            'book_pickup' => isset($data['dossier_id']) ? "/citizen/book?kind=pickup&dossier={$data['dossier_id']}" : '/citizen/book?kind=pickup',
            'rebook', 'book_slot' => '/citizen/book?kind=deposit',
            default => '/citizen',
        };
    }
}
