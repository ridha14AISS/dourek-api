<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Models\BookingWarning;
use App\Models\User;
use App\Notifications\Concerns\PushesToPhone;
use Illuminate\Notifications\Notification;

/** إنذار للمواطن بعد إلغاء متأخر لموعد إيداع، مع عدد إنذاراته وما يترتب عليها */
class LateCancellationWarning extends Notification
{
    use PushesToPhone;

    public function __construct(private BookingWarning $warning) {}

    public function toArray(object $notifiable): array
    {
        $policy = User::penaltyPolicy();
        $count  = $notifiable instanceof User ? $notifiable->strikes()->count() : 1;
        $until  = $notifiable instanceof User ? $notifiable->bookingBlockedUntil() : null;

        $type  = DocumentType::tryFrom((string) $this->warning->document_type);
        $label = $type ? $type->label() : 'وثيقتك';
        $at    = $this->warning->appointment_starts_at;
        $when  = $at->toDateString().' الساعة '.$at->format('H:i');

        $consequence = $until
            ? "بلغت {$policy['max_absences']} إنذارات خلال {$policy['window_months']} أشهر، فلا يمكنك حجز موعد جديد حتى {$until->toDateString()}."
            : "عند بلوغ {$policy['max_absences']} إنذارات (مع حالات الغياب) خلال {$policy['window_months']} أشهر يُمنع الحجز {$policy['block_days']} يومًا. ألغِ مبكرًا لتتجنب الإنذار.";

        return [
            'type'           => 'booking_warning',
            'title'          => "إنذار {$count} من {$policy['max_absences']}: إلغاء متأخر",
            'message'        => "ألغيت موعد {$label} ({$when}) قبل أقل من ".config('appointments.late_cancel_hours', 24)." ساعة من وقته، فسُجّل عليك إنذار. {$consequence}",
            // الملف حُذف مع الإلغاء: لا مراجع إلى سجلات غير موجودة
            'dossier_id'     => null,
            'appointment_id' => null,
            'receipt_number' => $this->warning->receipt_number,
            'document_type'  => $type?->value,
            'warnings'       => $count,
            'blocked_until'  => $until?->toIso8601String(),
            'action'         => $until ? null : 'rebook',
        ];
    }
}
