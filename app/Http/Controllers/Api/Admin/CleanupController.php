<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ActivityAction;
use App\Events\StaffActionPerformed;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * تنظيف البيانات القديمة: الإشعارات المقروءة الأقدم من N يومًا.
 * (لا وثائق مرفوعة بعد الآن؛ الملفات والمواعيد والسجل تبقى لأنها أساس الإحصائيات وأثر التدقيق.)
 */
class CleanupController extends Controller
{
    /** معاينة ما سيُحذف دون حذف أي شيء */
    public function preview(Request $request): JsonResponse
    {
        $days = $this->days($request);

        return response()->json(['data' => [
            'days'          => $days,
            'notifications' => $this->notificationsQuery(now()->subDays($days))->count(),
        ]]);
    }

    public function purge(Request $request): JsonResponse
    {
        $days    = $this->days($request);
        $deleted = $this->notificationsQuery(now()->subDays($days))->delete();

        StaffActionPerformed::dispatch(ActivityAction::DocumentsPurged, null, [
            'older_than_days' => $days,
            'notifications'   => $deleted,
        ]);

        return response()->json([
            'message' => 'اكتمل التنظيف.',
            'data'    => ['notifications' => $deleted],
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

    private function notificationsQuery($cutoff)
    {
        return DatabaseNotification::whereNotNull('read_at')->where('created_at', '<', $cutoff);
    }
}
