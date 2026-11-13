<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\ActivityAction;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityReport;
use App\Support\ActivityPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** «نشاطي»: يرى العون (أو المدير العامل في فضاء العون) سجله هو فقط، قراءة فقط */
class MyActivityController extends Controller
{
    public function __invoke(Request $request, ActivityReport $report): JsonResponse
    {
        $period = ActivityPeriod::fromRequest($request);

        $filters = $request->validate([
            'action' => ['nullable', Rule::enum(ActivityAction::class)],
        ]);

        // actor_id يؤخذ من الجلسة دائمًا: لا يمكن طلب سجل شخص آخر
        $page = $report
            ->logs($period, ['actor_id' => $request->user()->id, 'action' => $filters['action'] ?? null])
            ->paginate((int) config('activity.per_page', 25));

        return response()->json([
            'range'   => $period->toArray(),
            'data'    => collect($page->items())->map(fn (ActivityLog $log) => $report->present($log))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
            'actions' => ActivityAction::options(),
        ]);
    }
}
