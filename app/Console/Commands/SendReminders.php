<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Notifications\AppointmentReminder;
use Illuminate\Console\Command;
use Throwable;

class SendReminders extends Command
{
    protected $signature = 'appointments:send-reminders';

    protected $description = 'إرسال تذكيرات قبل 24 ساعة وقبل ساعتين من الموعد مع رابط إلغاء موقّع بضغطة واحدة';

    public function handle(): int
    {
        $sent24 = $this->sendWindow('24h', 'reminded_24h_at', [now()->addHours(23), now()->addHours(25)]);
        $sent2  = $this->sendWindow('2h', 'reminded_2h_at', [now()->addMinutes(90), now()->addMinutes(150)]);

        $this->info("تم إرسال {$sent24} تذكيرًا (24 ساعة) و{$sent2} تذكيرًا (ساعتان).");

        return self::SUCCESS;
    }

    private function sendWindow(string $window, string $col, array $range): int
    {
        $count = 0;

        Appointment::where('status', AppointmentStatus::Booked->value)
            ->whereNull($col)
            ->whereHas('timeSlot', fn ($q) => $q->whereBetween('starts_at', $range))
            ->with(['dossier.user', 'timeSlot'])
            ->chunkById(100, function ($chunk) use ($window, $col, &$count) {
                foreach ($chunk as $appt) {
                    try {
                        $appt->dossier?->user?->notify(new AppointmentReminder($appt, $window));
                        app(\App\Services\ActivityLogger::class)->asSystem(fn () => $appt->update([$col => now()]));
                        $count++;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }
}

