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
        $count  = 0;
        $grace  = (int) config('appointments.absence_grace_minutes', 10);
        $cutoff = now()->subMinutes($grace);

        Appointment::where('status', AppointmentStatus::Booked->value)
            ->whereHas('timeSlot', fn ($q) => $q->where('ends_at', '<', $cutoff))
            ->chunkById(100, function ($appointments) use (&$count) {
                foreach ($appointments as $candidate) {
                    $missed = app(\App\Services\ActivityLogger::class)->asSystem(fn () => DB::transaction(function () use ($candidate) {
                        // نقفل الموعد والملف ونعيد قراءتهما: قد يكون العون سجّل الحضور للتو
                        $appointment = Appointment::whereKey($candidate->id)
                            ->lockForUpdate()
                            ->with('timeSlot')
                            ->first();

                        if (! $appointment || $appointment->status !== AppointmentStatus::Booked) {
                            return null;
                        }

                        $dossier = $appointment->dossier()->lockForUpdate()->with('user')->first();
                        if (! $dossier) {
                            return null;
                        }

                        $appointment->update(['status' => AppointmentStatus::Missed]);

                        // فوات موعد الاستلام لا يغيّر الملف: الوثيقة تبقى «جاهزة» حتى يحجز موعدًا آخر
                        if ($appointment->isPickup()) {
                            $dossier->logs()->create([
                                'from_status' => $dossier->status->value,
                                'to_status'   => $dossier->status->value,
                                'changed_by'  => null,
                                'note'        => 'لم يحضر في موعد الاستلام',
                            ]);
                        } else {
                            $dossier->changeStatus(DossierStatus::Absent, null, 'لم يحضر في موعده');
                        }

                        $appointment->setRelation('dossier', $dossier);

                        return $appointment;
                    }));

                    if (! $missed) {
                        continue;
                    }

                    $count++;

                    // بعد نجاح المعاملة: الإشعار لا يُفشل التعليم إن تعثر
                    try {
                        $missed->dossier->user?->notify(new AppointmentMissed($missed));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("تم تعليم {$count} موعدًا كغائب.");

        return self::SUCCESS;
    }
}
