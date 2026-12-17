<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Models\Appointment;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class AppointmentReminder extends Notification
{
    public function __construct(
        private Appointment $appointment,
        private string $window // '24h' | '2h'
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $dossier  = $this->appointment->dossier;
        $slot     = $this->appointment->timeSlot;
        $startsAt = $this->appointment->startsAt();
        $date     = $slot->slot_date->toDateString();
        $time     = substr($slot->start_time, 0, 5);

        $type = $dossier->document_type;
        $type = $type instanceof DocumentType ? $type : DocumentType::from($type);

        $cancelUrl = URL::temporarySignedRoute(
            'appointments.cancel-signed',
            $startsAt,
            ['appointment' => $this->appointment->id]
        );

        $windowLabel = $this->window === '2h' ? 'بعد حوالي ساعتين' : 'غدًا (خلال 24 ساعة)';

        $message = $this->appointment->isPickup()
            ? "تذكير: لديك موعد لاستلام {$type->label()} بتاريخ {$date} على الساعة {$time}. أحضر بطاقة تعريفك ووصل الموعد. إن تعذّر حضورك يمكنك إلغاؤه بضغطة واحدة."
            : "تذكير: لديك موعد لـ {$type->label()} بتاريخ {$date} على الساعة {$time}. لا تنسَ إحضار الوثائق المطلوبة. إن تعذّر حضورك يمكنك إلغاؤه بضغطة واحدة ليُتاح لغيرك.";

        return [
            'type'           => 'appointment_reminder',
            'window'         => $this->window,
            'title'          => "تذكير بموعدك ({$windowLabel})",
            'message'        => $message,
            'kind'           => $this->appointment->kind->value,
            'dossier_id'     => $dossier->id,
            'appointment_id' => $this->appointment->id,
            'receipt_number' => $dossier->receipt_number,
            'document_type'  => $type->value,
            'cancel_url'     => $cancelUrl,
            'action'         => 'reminder',
        ];
    }
}

