<?php

namespace App\Notifications;

use App\Enums\DocumentType;
use App\Models\Appointment;
use App\Notifications\Concerns\PushesToPhone;
use Illuminate\Notifications\Notification;

class AppointmentMissed extends Notification
{
    use PushesToPhone;
    public function __construct(private Appointment $appointment) {}


    public function toArray(object $notifiable): array
    {
        $dossier = $this->appointment->dossier;
        $slot    = $this->appointment->timeSlot;
        $date    = $slot->slot_date->toDateString();
        $time    = substr($slot->start_time, 0, 5);

        $type = $dossier->document_type;
        $type = $type instanceof DocumentType ? $type : DocumentType::from($type);

        if ($this->appointment->isPickup()) {
            return [
                'type'           => 'pickup_missed',
                'title'          => 'فاتك موعد الاستلام',
                'message'        => "لم تحضر لاستلام {$type->label()} بتاريخ {$date} الساعة {$time}. وثيقتك ما زالت جاهزة، احجز موعدًا آخر لاستلامها.",
                'dossier_id'     => $dossier->id,
                'appointment_id' => $this->appointment->id,
                'receipt_number' => $dossier->receipt_number,
                'document_type'  => $type->value,
                'action'         => 'book_pickup',
            ];
        }

        return [
            'type'           => 'appointment_missed',
            'title'          => 'فاتك موعدك',
            'message'        => "لم تحضر في موعدك بتاريخ {$date} الساعة {$time} ({$type->label()}). يُحتسب هذا الغياب إنذارًا{$this->strikeNote($notifiable)}، ويُحذف ملف الطلب تلقائيًا في نهاية اليوم. هل تريد حجز موعد جديد؟",
            'dossier_id'     => $dossier->id,
            'appointment_id' => $this->appointment->id,
            'receipt_number' => $dossier->receipt_number,
            'document_type'  => $type->value,
            'action'         => 'rebook',
        ];
    }

    /** « (إنذار 2 من 3)» بحسب سياسة الإنذارات */
    private function strikeNote(object $notifiable): string
    {
        if (! $notifiable instanceof \App\Models\User) {
            return '';
        }

        return ' (إنذار '.$notifiable->strikes()->count().' من '.\App\Models\User::penaltyPolicy()['max_absences'].')';
    }
}
