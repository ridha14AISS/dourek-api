<?php

namespace App\Services;

use App\Enums\DossierStatus;
use App\Models\Dossier;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * تحرير المساحة بطريقتين مختلفتين عمدًا:
 *
 * 1) purgeDocuments: يحذف الوثائق المرفوعة فقط (الملفات من القرص وصفوفها)، ويُبقي الملف والموعد
 *    وسجل الحالات. هذا ما يستعمله التنظيف الجماعي للمدير، فتبقى الإحصائيات (EF15) وأثر التدقيق سليمين.
 *
 * 2) purge: حذف الملف كاملًا (بموعده وسجله وإشعاراته). خيار المواطن لملفه هو فقط، وللحالات
 *    التي لا يبقى فيها ما يتتبعه: مرفوض أو غياب أو ملغى. «جاهز للاستلام» لا يُحذف أبدًا لأن
 *    النظام لا يملك حالة «تم الاستلام»، فقد تكون الوثيقة ما زالت عند الشباك.
 */
class DossierPurger
{
    /** حالات يجوز فيها حذف الملف كاملًا */
    public static function deletableStatuses(): array
    {
        return [
            DossierStatus::Rejected->value,
            DossierStatus::Absent->value,
            DossierStatus::Cancelled->value,
        ];
    }

    /** حالات يجوز فيها حذف الوثائق المرفوعة وحدها (بعد انقضاء مدة الاحتفاظ) */
    public static function documentPurgeStatuses(): array
    {
        return array_merge(self::deletableStatuses(), [DossierStatus::Ready->value]);
    }

    public function canPurge(Dossier $dossier): bool
    {
        return in_array($dossier->status->value, self::deletableStatuses(), true);
    }

    /**
     * حذف الوثائق المرفوعة فقط.
     *
     * @return array{documents:int, bytes:int}
     */
    public function purgeDocuments(Dossier $dossier): array
    {
        $dossier->loadMissing('documents');

        $paths = $dossier->documents->pluck('path')->all();
        $bytes = $this->bytesOf($paths);
        $count = count($paths);

        if ($count === 0) {
            return ['documents' => 0, 'bytes' => 0];
        }

        DB::transaction(fn () => $dossier->documents()->delete());

        $this->deleteFiles($paths, $dossier->id);

        return ['documents' => $count, 'bytes' => $bytes];
    }

    /** حذف الملف كاملًا. يعيد عدد البايتات المحرَّرة من القرص */
    public function purge(Dossier $dossier): int
    {
        $dossier->loadMissing('documents');

        $paths = $dossier->documents->pluck('path')->all();
        $bytes = $this->bytesOf($paths);

        DB::transaction(function () use ($dossier) {
            // إشعارات هذا الملف وحدها، باستعلام واحد على القاعدة لا بالمرور على كل إشعارات المواطن
            DatabaseNotification::query()
                ->where('notifiable_type', $dossier->citizen()->getRelated()->getMorphClass())
                ->where('notifiable_id', $dossier->citizen_id)
                ->where('data->dossier_id', $dossier->id)
                ->delete();

            $dossier->delete(); // الوثائق والموعد والسجل تُحذف بالتسلسل (cascade)
        });

        $this->deleteFiles($paths, $dossier->id);

        return $bytes;
    }

    /** مجموع أحجام ملفات لا تعطّل غيابُ أيٍّ منها العملية */
    public function bytesOf(array $paths): int
    {
        $bytes = 0;

        foreach ($paths as $path) {
            try {
                if (Storage::disk('local')->exists($path)) {
                    $bytes += Storage::disk('local')->size($path);
                }
            } catch (Throwable) {
                // ملف مفقود أو غير مقروء: نتجاهله ونكمل
            }
        }

        return $bytes;
    }

    private function deleteFiles(array $paths, int $dossierId): void
    {
        foreach ($paths as $path) {
            try {
                Storage::disk('local')->delete($path);
            } catch (Throwable) {
                // لا يمنع غياب ملف إتمام التنظيف
            }
        }

        try {
            Storage::disk('local')->deleteDirectory("dossiers/{$dossierId}");
        } catch (Throwable) {
        }
    }
}
