<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** رسالة بريد عربية (من اليمين إلى اليسار) تحمل نص إشعار المواطن وزرًا لفتح «دورك» */
class NotificationEmail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $name,
        public string $title,
        public string $body,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'دورك: '.$this->title);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notification', text: 'emails.notification-text');
    }
}
