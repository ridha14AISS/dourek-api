<?php

namespace App\Notifications;

use App\Models\TimeSlot;
use Illuminate\Notifications\Notification;

class SlotAvailable extends Notification
{
    public function __construct(private TimeSlot $timeSlot) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $date  = $this->timeSlot->slot_date->toDateString();
        $start = substr($this->timeSlot->start_time, 0, 5);
        $end   = substr($this->timeSlot->end_time, 0, 5);

        return [
            'type'         => 'slot_available',
            'title'        => 'توفّر مقعد في الفترة التي تنتظرها',
            'message'      => "توفّر مكان شاغر في فترة يوم {$date} ({$start} - {$end}). بادر بالحجز قبل امتلائها.",
            'time_slot_id' => $this->timeSlot->id,
            'date'         => $date,
            'start_time'   => $start,
            'end_time'     => $end,
            'action'       => 'book_slot',
        ];
    }
}

