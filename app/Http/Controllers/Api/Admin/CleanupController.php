<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Services\DossierPurger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * تنظيف البيانات القديمة لتحرير المساحة.
 *
 * يحذف الوثائق المرفوعة فقط (الجزء الثقيل والحساس، خصوصًا وأنها قد تخص قاصرين)
 * ويُبقي الملف والموعد والسجل لأنها خفيفة وهي أساس الإحصائيات وأثر التدقيق.
 */
class CleanupController extends Controller
{
    /** معاينة ما سيُحذف دون حذف أي شيء */
    public function preview(Request $request, DossierPurger $purger): JsonResponse
    {
        $days   = $this->days($request);
        $cutoff = now()->subDays($days);

        // على دفعات كما في التنفيذ: لا نحمّل كل الملفات القديمة في الذاكرة دفعة واحدة
        $dossiers  = 0;
        $documents = 0;
        $bytes     = 0;

        $this->dossiersQuery($cutoff)
            ->select('id')
            ->with('documents:id,dossier_id,path')
            ->chunkById(100, function ($chunk) use ($purger, &$dossiers, &$documents, &$bytes) {
                foreach ($chunk as $dossier) {
                    $dossiers++;
                    $documents += $dossier->documents->count();
                    $bytes     += $purger->bytesOf($dossier->documents->pluck('path')->all());
                }
            });

        return response()->json(['data' => [
            'days'          => $days,
            'dossiers'      => $dossiers,
            'documents'     => $documents,
            'bytes'         => $bytes,
            'notifications' => $this->notificationsQuery($cutoff)->count(),
        ]]);
    }

    /** تنفيذ الحذف: وثائق الملفات المنتهية الأقدم من N يومًا + الإشعارات المقروءة القديمة */
    public function purge(Request $request, DossierPurger $purger): JsonResponse
    {
        $days   = $this->days($request);
        $cutoff = now()->subDays($days);

        $dossiersTouched = 0;
        $documentsDeleted = 0;
        $bytesFreed       = 0;

        $this->dossiersQuery($cutoff)->with('documents')->chunkById(100, function ($chunk) use ($purger, &$dossiersTouched, &$documentsDeleted, &$bytesFreed) {
            foreach ($chunk as $dossier) {
                $result = $purger->purgeDocuments($dossier);

                if ($result['documents'] > 0) {
                    $dossiersTouched++;
                    $documentsDeleted += $result['documents'];
                    $bytesFreed       += $result['bytes'];
                }
            }
        });

        $notificationsDeleted = $this->notificationsQuery($cutoff)->delete();

        \App\Events\StaffActionPerformed::dispatch(\App\Enums\ActivityAction::DocumentsPurged, null, [
            'older_than_days' => $days,
            'dossiers'        => $dossiersTouched,
            'documents'       => $documentsDeleted,
            'notifications'   => $notificationsDeleted,
        ]);

        return response()->json([
            'message' => 'اكتمل التنظيف.',
            'data'    => [
                'dossiers'      => $dossiersTouched,
                'documents'     => $documentsDeleted,
                'bytes'         => $bytesFreed,
                'notifications' => $notificationsDeleted,
            ],
        ]);
    }

    private function days(Request $request): int
    {
        return (int) $request->validate([
            'days' => ['required', 'integer', 'min:7', 'max:3650'],
        ], [
            'days.min' => 'أقل مدة مسموحة للتنظيف هي 7 أيام.',
        ])['days'];
    }

    /** ملفات منتهية انقضت مدتها وما زالت لها وثائق على القرص */
    private function dossiersQuery($cutoff)
    {
        return Dossier::whereIn('status', DossierPurger::documentPurgeStatuses())
            ->where('updated_at', '<', $cutoff)
            ->whereHas('documents');
    }

    private function notificationsQuery($cutoff)
    {
        return DatabaseNotification::whereNotNull('read_at')->where('created_at', '<', $cutoff);
    }
}
