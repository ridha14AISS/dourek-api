<?php

namespace App\Console\Commands;

use App\Enums\DossierStatus;
use App\Models\Dossier;
use App\Services\ActivityLogger;
use App\Services\DossierPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ملف الغائب يُحذف تلقائيًا بعد انتهاء اليوم الذي سُجّل فيه الغياب. يبقى حتى منتصف الليل
 * ليستطيع العون «إلغاء الغياب» إن أخطأ أو كان للمواطن عذر. الإنذار والإشعار يبقيان بعد الحذف.
 */
class PurgeAbsentDossiers extends Command
{
    protected $signature = 'dossiers:purge-absent';

    protected $description = 'حذف ملفات الغائبين بعد انتهاء يوم تسجيل الغياب';

    public function handle(DossierPurger $purger, ActivityLogger $logger): int
    {
        $count = 0;

        // فهرس (status, updated_at): updated_at هو وقت تسجيل الغياب
        $due = fn () => Dossier::where('status', DossierStatus::Absent->value)->where('updated_at', '<', today());

        $due()->select('id')->chunkById(100, function ($dossiers) use ($due, $purger, $logger, &$count) {
            foreach ($dossiers as $candidate) {
                try {
                    $count += $logger->asSystem(fn () => DB::transaction(function () use ($candidate, $due, $purger) {
                        // نعيد الفحص مع القفل: قد يكون العون ألغى الغياب للتو
                        $dossier = $due()->whereKey($candidate->id)->lockForUpdate()->first();
                        if (! $dossier) {
                            return 0;
                        }

                        $purger->purge($dossier, keepMissedNotice: true);

                        return 1;
                    }, 3));
                } catch (Throwable $e) {
                    report($e); // ملف متعثر لا يوقف البقية
                }
            }
        });

        $this->info("حُذف {$count} ملفًا لغائبين.");

        return self::SUCCESS;
    }
}
