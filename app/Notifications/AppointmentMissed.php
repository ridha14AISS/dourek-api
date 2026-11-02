<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Models\Appointment;
use Illuminate\Notifications\Notification;

class AppointmentMissed extends Notification
{
    public function __construct(private Appointment $appointment) {}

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

        $type = $dossier->document_type;
        $type = $type instanceof DocumentType ? $type : DocumentType::from($type);

        return [
            'type'           => 'appointment_missed',
            'title'          => 'فاتك موعدك',
            'message'        => "لم تحضر في موعدك بتاريخ {$date} الساعة {$time} ({$type->label()}). هل تريد حجز موعد جديد؟",
            'dossier_id'     => $dossier->id,
            'appointment_id' => $this->appointment->id,
            'receipt_number' => $dossier->receipt_number,
            'document_type'  => $type->value,
            'action'         => 'rebook',
        ];
    }
}