<?php

namespace App\Observers;

use App\Enums\ActivityAction;
use App\Enums\DossierStatus;
use App\Models\Dossier;
use App\Services\ActivityLogger;

/**
 * يحوّل تغيّرات الملف إلى أسطر في سجل النشاط، من مكان واحد.
 *
 * - الحضور وإلغاء الغياب والتسليم تُسجَّل من AppointmentActivityObserver (فلا تُكرَّر هنا «تم الاستقبال» و«تم التسليم»).
 * - الإلغاء بسبب إغلاق يوم يُسجَّل كسطر واحد «إغلاق يوم» (ClosedDayActivityObserver) لا سطرًا لكل ملف.
 * - أعمال المواطن يتجاهلها ActivityLogger لأن الفاعل ليس عونًا ولا مديرًا ولا النظام.
 */
class DossierActivityObserver
{
    public function __construct(private ActivityLogger $logger) {}

    public function updated(Dossier $dossier): void
    {
        if ($dossier->wasChanged('status')) {
            $this->statusChanged($dossier);
        }

        if ($dossier->wasChanged('birth_date')) {
            $old = $dossier->getOriginal('birth_date');

            $this->logger->log(ActivityAction::BirthDateCorrected, $dossier, [
                'meta' => [
                    'old_birth_date' => $old ? (is_string($old) ? substr($old, 0, 10) : $old->toDateString()) : null,
                    'new_birth_date' => $dossier->birth_date?->toDateString(),
                ],
            ]);
        }
    }

    private function statusChanged(Dossier $dossier): void
    {
        $action = match ($dossier->status) {
            DossierStatus::Processing => ActivityAction::ProcessingStarted,
            DossierStatus::Ready      => ActivityAction::DossierReady,
            DossierStatus::Rejected   => ActivityAction::DossierRejected,
            DossierStatus::Absent     => ActivityAction::MarkedAbsent,
            default                   => null,
        };

        if (! $action) {
            return;
        }

        $old = $dossier->getOriginal('status');

        $this->logger->log($action, $dossier, [
            'old_status' => $old instanceof DossierStatus ? $old->value : $old,
            'new_status' => $dossier->status->value,
            'note'       => $dossier->status === DossierStatus::Rejected ? $dossier->rejection_reason : null,
        ]);
    }
}
