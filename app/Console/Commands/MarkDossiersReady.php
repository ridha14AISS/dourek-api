<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Models\Dossier;
use App\Notifications\DossierStatusChanged;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * الوثيقة تصبح «جاهزة للاستلام» تلقائيًا بعد مرور مدة ثابتة (15 يومًا افتراضيًا)
 * على إيداع الملف عند الشباك، ويُرسَل للمواطن إشعار يدعوه إلى حجز موعد الاستلام.
 * الملفات المرفوضة لا تُمسّ، والعون يستطيع دائمًا جعلها جاهزة قبل المدة.
 */
class MarkDossiersReady extends Command
{
    protected $signature = 'dossiers:auto-ready';

    protected $description = 'جعل الوثائق جاهزة للاستلام تلقائيًا بعد مرور المدة على إيداع الملف';

    public function handle(ActivityLogger $logger): int
    {
        $days   = Dossier::readyAfterDays();
        $cutoff = now()->subDays($days);
        $count  = 0;

        // status مفهرس (dossiers.status,updated_at)، والموعد عبر الفهرس الفريد (dossier_id,kind)
        Dossier::whereIn('status', [DossierStatus::Received->value, DossierStatus::Processing->value])
            ->whereHas('appointment', fn ($q) => $q
                ->where('status', AppointmentStatus::Attended->value)
                ->where('checked_in_at', '<=', $cutoff))
            ->chunkById(100, function ($dossiers) use ($logger, $days, &$count) {
                foreach ($dossiers as $candidate) {
                    $ready = $logger->asSystem(fn () => DB::transaction(function () use ($candidate, $days) {
                        // نعيد القراءة مع القفل: قد يكون العون غيّر الحالة للتو (رفض أو جاهز)
                        $dossier = Dossier::whereKey($candidate->id)->lockForUpdate()->with('citizen')->first();

                        if (! $dossier || ! in_array($dossier->status, [DossierStatus::Received, DossierStatus::Processing], true)) {
                            return null;
                        }

                        $from = $dossier->status;
                        $dossier->changeStatus(DossierStatus::Ready, null, "جاهزة تلقائيًا بعد مرور {$days} يومًا على إيداع الملف");

                        return [$dossier, $from];
                    }));

                    if (! $ready) {
                        continue;
                    }

                    $count++;
                    [$dossier, $from] = $ready;

                    // بعد نجاح المعاملة: تعثّر الإشعار لا يُلغي الجهوزية
                    try {
                        $dossier->citizen?->notify(new DossierStatusChanged($dossier, $from, DossierStatus::Ready));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("أصبحت {$count} وثيقة جاهزة للاستلام.");

        return self::SUCCESS;
    }
}
