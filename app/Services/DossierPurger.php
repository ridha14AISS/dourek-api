<?php

namespace App\Services;

use App\Enums\DossierStatus;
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

    public function purge(Dossier $dossier): void
    {
        DB::transaction(function () use ($dossier) {
            // إشعارات هذا الملف وحدها، باستعلام واحد على القاعدة لا بالمرور على كل إشعارات المواطن
            DatabaseNotification::query()
                ->where('notifiable_type', $dossier->citizen()->getRelated()->getMorphClass())
                ->where('notifiable_id', $dossier->citizen_id)
                ->where('data->dossier_id', $dossier->id)
                ->delete();

            $dossier->delete(); // المواعيد والسجل تُحذف بالتسلسل (cascade)
        });
    }
}
