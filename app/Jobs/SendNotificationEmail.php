<?php

namespace App\Jobs;

use App\Mail\NotificationEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

/** إرسال نسخة بريدية من إشعار المواطن (بيانات نصية فقط، بلا نماذج قد تُحذف قبل التنفيذ) */
class SendNotificationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var int[] انتظار بين المحاولات (ثوانٍ) إن تعثّر خادم البريد */
    public array $backoff = [60, 300];

    public function __construct(
        public string $email,
        public string $name,
        public string $title,
        public string $body,
        public string $url,
    ) {}

    public function handle(): void
    {
        Mail::to($this->email)->send(new NotificationEmail($this->name, $this->title, $this->body, $this->url));
    }
}
