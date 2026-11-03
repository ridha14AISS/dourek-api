<?php

namespace App\Listeners;

use App\Events\AppointmentCancelled;
use App\Models\WaitlistEntry;
use App\Notifications\SlotAvailable;
use Throwable;

class NotifyWaitlistOnCancellation
{
    public function handle(AppointmentCancelled $event): void
    {
        $slot = $event->appointment->timeSlot;
        if (! $slot) {
            return;
        }

        // نُشعر أول 3 في قائمة الانتظار لهذه الفترة؛ الحجز نفسه محمي بقفل السعة (التسابق مشروع)
        $entries = WaitlistEntry::where('time_slot_id', $slot->id)
            ->where('status', 'waiting')
            ->orderBy('created_at')
            ->limit(3)
            ->with('user')
            ->get();

        foreach ($entries as $entry) {
            $entry->update([
                'status'     => 'offered',
                'offered_at' => now(),
            ]);

            try {
                $entry->user?->notify(new SlotAvailable($slot));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}

