<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ActivityAction;
use App\Events\StaffActionPerformed;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityExport;
use App\Services\ActivityReport;
use App\Support\ActivityPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Http\Response;

/**
 * سجل نشاط الأعوان (للمدير فقط، قراءة فقط).
 * لا يوجد هنا ولا في أي مكان آخر مسار يعدّل السجل أو يحذف منه.
 */
class ActivityController extends Controller
{
    public function __construct(private ActivityReport $report) {}

    /** جدول الملخص + التنبيهات للفترة المختارة */
    public function summary(Request $request): JsonResponse
    {
        $period = ActivityPeriod::fromRequest($request);
        $rows   = $this->report->summary($period);

        return response()->json([
            'range'  => $period->toArray(),
            'data'   => $rows,
            'alerts' => $this->report->alerts($period, $rows),
            'config' => [
                'rejection_rate'     => (float) config('activity.alerts.rejection_rate'),
                'min_decisions'      => (int) config('activity.alerts.min_decisions'),
                'max_status_changes' => (int) config('activity.alerts.max_status_changes'),
                'working_hours'      => config('activity.working_hours'),
            ],
            'actions' => ActivityAction::options(),
        ]);
    }

    /** السجل المفصّل (25 في الصفحة) مع مرشحات الفاعل ونوع العملية والتاريخ */
    public function logs(Request $request): JsonResponse
    {
        $period  = ActivityPeriod::fromRequest($request);
        $filters = $this->filters($request);

        $page = $this->report->logs($period, $filters)->paginate((int) config('activity.per_page', 25));

        return response()->json([
            'range' => $period->toArray(),
            'data'  => collect($page->items())->map(fn (ActivityLog $log) => $this->report->present($log))->values(),
            'meta'  => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    /**
     * تصدير العرض الحالي إلى ملف Excel (.xlsx) منسّق، يفتح بالعربية من اليمين لليسار.
     * scope=summary يصدّر جدول الملخص، و scope=logs يصدّر السجل المفصّل بالمرشحات نفسها.
     * التصدير نفسه يُكتب في السجل.
     */
    public function export(Request $request, ActivityExport $export): Response
    {
        $request->validate(['scope' => ['nullable', 'in:summary,logs']]);

        $period  = ActivityPeriod::fromRequest($request);
        $filters = $this->filters($request);
        $scope   = $request->query('scope', 'summary');

        // نبني الملف أولًا ثم نسجّل التصدير، فلا يظهر سطر التصدير داخل الملف نفسه
        [$bytes, $rows] = $scope === 'logs'
            ? $export->logs($period, $filters, $request->user())
            : $export->summary($period, $request->user());

        StaffActionPerformed::dispatch(ActivityAction::LogExported, null, array_filter([
            'scope'      => $scope,
            'from'       => $period->start->toDateString(),
            'to'         => $period->lastDay()->toDateString(),
            'rows'       => $rows,
            'actor_id'   => $filters['actor_id'] ?? null,
            'actor_role' => $filters['actor_role'] ?? null,
            'filter_action' => $filters['action'] ?? null,
        ], fn ($v) => $v !== null));

        $name = sprintf('dourek-activity-%s-%s_%s.xlsx', $scope, $period->start->toDateString(), $period->lastDay()->toDateString());

        return response($bytes, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Content-Length'      => (string) strlen($bytes),
            'Cache-Control'       => 'no-store',
        ]);
    }

    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'actor_id'   => ['nullable', 'integer', 'min:1'],
            'actor_role' => ['nullable', 'in:agent,admin,system'],
            'action'     => ['nullable', Rule::enum(ActivityAction::class)],
        ]);

        if (isset($filters['actor_id'])) {
            $filters['actor_id'] = (int) $filters['actor_id'];
        }

        return $filters;
    }
}
