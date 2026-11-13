<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ActivityAction;
use App\Events\StaffActionPerformed;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityReport;
use App\Support\ActivityPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
     * تصدير العرض الحالي إلى CSV (يفتحه Excel مباشرة بالعربية بفضل BOM).
     * scope=summary يصدّر جدول الملخص، و scope=logs يصدّر السجل المفصّل بالمرشحات نفسها.
     * التصدير نفسه يُكتب في السجل.
     */
    public function export(Request $request): StreamedResponse
    {
        $request->validate(['scope' => ['nullable', 'in:summary,logs']]);

        $period  = ActivityPeriod::fromRequest($request);
        $filters = $this->filters($request);
        $scope   = $request->query('scope', 'summary');

        // نبني الملف أولًا ثم نسجّل التصدير، فلا يظهر سطر التصدير داخل الملف نفسه
        $file = fopen('php://temp', 'w+');
        fwrite($file, "\xEF\xBB\xBF");

        $rows = $scope === 'logs'
            ? $this->writeLogs($file, $period, $filters)
            : $this->writeSummary($file, $period);

        StaffActionPerformed::dispatch(ActivityAction::LogExported, null, array_filter([
            'scope'      => $scope,
            'from'       => $period->start->toDateString(),
            'to'         => $period->lastDay()->toDateString(),
            'rows'       => $rows,
            'actor_id'   => $filters['actor_id'] ?? null,
            'actor_role' => $filters['actor_role'] ?? null,
            'filter_action' => $filters['action'] ?? null,
        ], fn ($v) => $v !== null));

        rewind($file);

        $name = sprintf('dourek-activity-%s-%s_%s.csv', $scope, $period->start->toDateString(), $period->lastDay()->toDateString());

        return response()->streamDownload(function () use ($file) {
            fpassthru($file);
            fclose($file);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param resource $file */
    private function writeSummary($file, ActivityPeriod $period): int
    {
        fputcsv($file, ['العون', 'الصفة', 'ملفات راجعها', 'قبلها', 'طلب تصحيحها', 'رفضها نهائيًا', 'جاهزة للاستلام', 'استقبلهم', 'نسبة طلبات التصحيح', 'نسبة الرفض']);

        $rows = $this->report->summary($period);

        foreach ($rows as $row) {
            fputcsv($file, array_map([$this, 'safeCell'], [
                $row['name'],
                $row['role'] === 'admin' ? 'مدير' : 'عون',
                $row['reviewed'],
                $row['approved'],
                $row['corrections'],
                $row['rejected'],
                $row['ready'],
                $row['checked_in'],
                $this->percent($row['correction_rate']),
                $this->percent($row['rejection_rate']),
            ]));
        }

        return count($rows);
    }

    /** @param resource $file */
    private function writeLogs($file, ActivityPeriod $period, array $filters): int
    {
        fputcsv($file, ['التاريخ', 'الساعة', 'الفاعل', 'الصفة', 'العملية', 'المرجع', 'آخر 4 من رقم التعريف', 'الحالة السابقة', 'الحالة الجديدة', 'الملاحظة أو السبب']);

        $count = 0;

        // بالتدفق: لا يُحمَّل السجل كله في الذاكرة
        $this->report->logs($period, $filters)->lazy(500)->each(function (ActivityLog $log) use ($file, &$count) {
            $row = $this->report->present($log);

            fputcsv($file, array_map([$this, 'safeCell'], [
                $log->created_at->format('Y-m-d'),
                $log->created_at->format('H:i'),
                $row['actor']['name'],
                match ($row['actor']['role']) { 'admin' => 'مدير', 'system' => 'النظام', default => 'عون' },
                $row['action']['label'],
                $row['subject']['reference'],
                $row['subject']['nin_last4'] ? '••••'.$row['subject']['nin_last4'] : '',
                $row['old_status'],
                $row['new_status'],
                $row['note'],
            ]));

            $count++;
        });

        return $count;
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

    private function percent(?float $rate): string
    {
        return $rate === null ? '—' : rtrim(rtrim(number_format($rate * 100, 1), '0'), '.').'%';
    }

    /** حماية من حقن الصيغ في Excel: الخلية التي تبدأ بـ = + - @ تُسبق بفاصلة عليا */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
