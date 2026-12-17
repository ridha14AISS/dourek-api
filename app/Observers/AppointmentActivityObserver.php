<?php

namespace App\Observers;

use App\Enums\ActivityAction;
use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Models\Appointment;
use App\Services\ActivityLogger;

/**
 * الحضور (إيداع الملف أو تسليم الوثيقة) وإلغاء الغياب والتذكيرات.
 * موضوع السطر هو الملف (ليُحسب تغيّر حالته في مكان واحد)، ورقم الموعد في meta.
 */
class AppointmentActivityObserver
{
    public function __construct(private ActivityLogger $logger) {}

    public function updated(Appointment $appointment): void
    {
        if ($appointment->wasChanged('status') && $appointment->status === AppointmentStatus::Attended) {
            $this->attended($appointment);
        } elseif ($appointment->wasChanged('excused_at')
            && $appointment->excused_at !== null
            && $appointment->status === AppointmentStatus::Missed) {
            // عذر مقبول: يبقى الملف «غائب» لكن الغياب لا يُحتسب
            $this->logger->log(ActivityAction::AbsenceReverted, $appointment->dossier, [
                'meta' => ['mode' => 'excuse', 'appointment_id' => $appointment->id],
            ]);
        }

        foreach (['reminded_24h_at' => '24h', 'reminded_2h_at' => '2h'] as $column => $window) {
            if ($appointment->wasChanged($column) && $appointment->{$column} !== null) {
                $this->logger->log(ActivityAction::ReminderSent, $appointment->dossier, [
                    'meta' => ['window' => $window, 'appointment_id' => $appointment->id],
                ]);
            }
        }
    }

    private function attended(Appointment $appointment): void
    {
        $previous = $appointment->getOriginal('status');
        $previous = $previous instanceof AppointmentStatus ? $previous : AppointmentStatus::tryFrom((string) $previous);
        $dossier  = $appointment->dossier;

        if ($appointment->isPickup()) {
            $this->logger->log(ActivityAction::DocumentDelivered, $dossier, [
                'old_status' => DossierStatus::Ready->value,
                'new_status' => DossierStatus::Delivered->value,
                'meta'       => ['appointment_id' => $appointment->id],
            ]);

            return;
        }

        if ($previous === AppointmentStatus::Missed) {
            // خطأ في الوسم: المواطن حضر فعلًا
            $this->logger->log(ActivityAction::AbsenceReverted, $dossier, [
                'old_status' => DossierStatus::Absent->value,
                'new_status' => DossierStatus::Received->value,
                'meta'       => ['mode' => 'attended', 'appointment_id' => $appointment->id],
            ]);

            return;
        }

        $this->logger->log(ActivityAction::CheckedIn, $dossier, [
            'old_status' => $dossier?->status?->value,
            'new_status' => DossierStatus::Received->value,
            'meta'       => ['appointment_id' => $appointment->id],
        ]);
    }
}
