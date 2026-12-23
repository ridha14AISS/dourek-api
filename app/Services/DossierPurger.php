<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Models\BookingWarning;
use App\Models\Dossier;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * حذف المواطن لملفه المنتهي (بمواعيده وسجله وإشعاراته). لا ملفات على القرص: الوثائق لا تُرفع.
 * «جاهز للاستلام» لا يُحذف لأن الوثيقة ما زالت عند الشباك بانتظار صاحبها.
 */
class DossierPurger
{
    /** حالات يجوز فيها حذف الملف كاملًا */
    public static function deletableStatuses(): array
    {
        return [
            DossierStatus::Delivered->value,
            DossierStatus::Rejected->value,
            DossierStatus::Absent->value,
            DossierStatus::Cancelled->value,
        ];
    }

    public function canPurge(Dossier $dossier): bool
    {
        return in_array($dossier->status->value, self::deletableStatuses(), true);
    }

    /** @param  bool  $keepMissedNotice  يُبقي إشعار الغياب عند الحذف التلقائي، ليعرف المواطن لماذا اختفى ملفه */
    public function purge(Dossier $dossier, bool $keepMissedNotice = false): void
    {
        DB::transaction(function () use ($dossier, $keepMissedNotice) {
            $this->recordAbsence($dossier);

            if ($keepMissedNotice) {
                // نفصل الإشعار عن السجلات التي ستُحذف، فلا يشمله حذف إشعارات الملف
                $dossier->citizen?->notifications()
                    ->where('data->dossier_id', (string) $dossier->id)
                    ->where('data->type', 'appointment_missed')
                    ->get()
                    ->each(fn ($n) => $n->update(['data' => array_merge($n->data, ['dossier_id' => null, 'appointment_id' => null])]));
            }

            // المقارنة نصية: مقارنة رقم بإشعار قيمته null (مثل الإنذار) تُفشل الحذف في الوضع الصارم لـ MySQL
            // إشعارات هذا الملف وحدها، باستعلام واحد على القاعدة لا بالمرور على كل إشعارات المواطن
            DatabaseNotification::query()
                ->where('notifiable_type', $dossier->citizen()->getRelated()->getMorphClass())
                ->where('notifiable_id', $dossier->citizen_id)
                ->where('data->dossier_id', (string) $dossier->id)
                ->delete();

            $dossier->delete(); // المواعيد والسجل تُحذف بالتسلسل (cascade)
        });
    }

    /**
     * الغياب يبقى محسوبًا بعد حذف الملف (إنذارات المواطن وإحصائيات المدير)، سواء حُذف تلقائيًا
     * أو حذفه المواطن بنفسه. توقيت الإنذار هو نهاية الموعد، كما لو بقي الموعد.
     */
    private function recordAbsence(Dossier $dossier): void
    {
        $appointment = $dossier->appointment()->with('timeSlot')->first();

        if ($dossier->status !== DossierStatus::Absent || $appointment?->status !== AppointmentStatus::Missed) {
            return;
        }

        (new BookingWarning)->forceFill([
            'user_id'               => $dossier->citizen_id,
            'reason'                => $appointment->excused_at ? BookingWarning::EXCUSED_ABSENCE : BookingWarning::ABSENCE,
            'appointment_starts_at' => $appointment->timeSlot->startsAt(),
            'document_type'         => $dossier->document_type->value,
            'receipt_number'        => $dossier->receipt_number,
            'created_at'            => $appointment->timeSlot->endsAt(),
        ])->save();
    }
}
