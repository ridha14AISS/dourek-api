<?php

use NotificationChannels\WebPush\PushSubscription;

return [

    /*
     * مفاتيح VAPID: تُولَّد مرة واحدة بالأمر `php artisan webpush:vapid` ولا تُغيَّر بعدها
     * (تغييرها يُبطل اشتراكات كل الأجهزة). المفتاح الخاص سرّي: مكانه .env أو متغيرات بيئة الخادم.
     * subject: رابط الموقع أو mailto: تعرفه خدمات الدفع (Google / Apple / Mozilla) إن احتاجت التواصل.
     */
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', env('FRONTEND_URL', env('APP_URL'))),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'pem_file' => env('VAPID_PEM_FILE'),
    ],

    'model' => PushSubscription::class,

    'table_name' => env('WEBPUSH_DB_TABLE', 'push_subscriptions'),

    'database_connection' => env('WEBPUSH_DB_CONNECTION', env('DB_CONNECTION', 'mysql')),

    // مهلة قصيرة: الإرسال يتم أثناء الطلب أو الأمر المجدول، ولا نريد أن يعلق بسبب خدمة دفع بطيئة
    'client_options' => ['timeout' => 8],

    'automatic_padding' => env('WEBPUSH_AUTOMATIC_PADDING', true),

];
