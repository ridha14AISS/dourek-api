<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Models\Appointment;
use Illuminate\Notifications\Notification;

class AppointmentCancelledByClosure extends Notification
{
    public function __construct(
        private Appointment $appointment,
        private ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $dossier = $this->appointment->dossier;
        $slot    = $this->appointment->timeSlot;
        $date    = $slot->slot_date->toDateString();
        $time    = substr($slot->start_time, 0, 5);
        $reason  = $this->reason ? " ({$this->reason})" : '';

        $type = $dossier->document_type;
        $type = $type instanceof DocumentType ? $type : DocumentType::from($type);

        $pickup = $this->appointment->isPickup();

        return [
            'type'           => 'appointment_cancelled',
            'title'          => $pickup ? 'تم إلغاء موعد الاستلام' : 'تم إلغاء موعدك',
            'message'        => $pickup
                ? "أُلغي موعد استلام وثيقتك بتاريخ {$date} الساعة {$time} بسبب إغلاق اليوم{$reason}. وثيقتك ما زالت جاهزة، احجز موعد استلام آخر."
                : "أُلغي موعدك بتاريخ {$date} الساعة {$time} بسبب إغلاق اليوم{$reason}، وحُذف ملف الطلب. يمكنك حجز موعد جديد في أي وقت.",
            // موعد الإيداع حُذف مع ملفه: لا نُبقي مراجع إلى سجلات غير موجودة
            'dossier_id'     => $pickup ? $dossier->id : null,
            'appointment_id' => $pickup ? $this->appointment->id : null,
            'receipt_number' => $dossier->receipt_number,
            'document_type'  => $type->value,
            'action'         => $pickup ? 'book_pickup' : 'rebook',
        ];
    }
}