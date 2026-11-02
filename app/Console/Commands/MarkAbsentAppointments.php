<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Models\Appointment;
use App\Notifications\AppointmentMissed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class MarkAbsentAppointments extends Command
{
    protected $signature = 'appointments:mark-absent';

    protected $description = 'وضع حالة «غائب» على المواعيد التي فات وقتها دون حضور';

    public function handle(): int
    {
        $count = 0;

        Appointment::where('status', AppointmentStatus::Booked->value)
            ->whereHas('timeSlot', fn ($q) =>
                $q->whereRaw('TIMESTAMP(slot_date, end_time) < ?', [now()->toDateTimeString()]))
            ->chunkById(100, function ($appointments) use (&$count) {
                foreach ($appointments as $candidate) {
                    $appointment = DB::transaction(function () use ($candidate) {
                        // نقفل الموعد ونعيد قراءته: قد يكون العون مسحه قبل لحظات
                        $appointment = Appointment::whereKey($candidate->id)
                            ->lockForUpdate()
                            ->with(['dossier.user', 'timeSlot']) // 'user' = اسم علاقة الملف بالمواطن
                            ->first();

                        if (! $appointment || $appointment->status !== AppointmentStatus::Booked) {
                            return null;
                        }

                        $appointment->update(['status' => AppointmentStatus::Missed]);
                        $appointment->dossier->changeStatus(
                            DossierStatus::Absent,
                            null,
                            'لم يحضر في موعده'
                        );

                        return $appointment;
                    });

                    if (! $appointment) {
                        continue;
                    }

                    $count++;

                    // بعد نجاح المعاملة: الإشعار لا يُفشل التعليم إن تعثر
                    try {
                        $appointment->dossier->user?->notify(new AppointmentMissed($appointment)); // نفس الاسم هنا
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("تم تعليم {$count} موعدًا كغائب.");

        return self::SUCCESS;
    }
}