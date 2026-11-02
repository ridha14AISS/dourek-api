<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClosedDay;
use App\Services\DayClosureService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClosedDayController extends Controller
{
    /** الأيام المغلقة من اليوم فصاعدًا */
    public function index(): JsonResponse
    {
        $days = ClosedDay::where('closed_date', '>=', today()->toDateString())
            ->orderBy('closed_date')
            ->get();

        return response()->json([
            'data' => $days->map(fn ($d) => $this->format($d))->values(),
        ]);
    }

    /** EF13 + EF16: إغلاق يوم (عطلة رسمية أو عطل تقني) */
    public function store(Request $request, DayClosureService $closure): JsonResponse
    {
        $data = $request->validate([
            'date'                => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'unique:closed_days,closed_date'],
            'reason'              => ['nullable', 'string', 'max:255'],
            'cancel_appointments' => ['nullable', 'boolean'],
        ], [
            'date.after_or_equal' => 'لا يمكن إغلاق يوم فات.',
            'date.unique'         => 'هذا اليوم مغلق مسبقًا.',
        ]);

        $result = $closure->close(
            Carbon::parse($data['date']),
            $data['reason'] ?? null,
            (bool) ($data['cancel_appointments'] ?? false),
            $request->user()
        );

        return response()->json([
            'data'                   => $this->format($result['closed_day']),
            'cancelled_appointments' => $result['cancelled'],
        ], 201);
    }

    /** إعادة فتح يوم (لا تُستعاد المواعيد التي أُلغيت عند الإغلاق) */
    public function destroy(ClosedDay $closedDay): JsonResponse
    {
        if ($closedDay->closed_date->lt(today())) {
            throw ValidationException::withMessages([
                'closed_day' => ['لا يمكن تعديل يوم مغلق فات.'],
            ]);
        }

        $closedDay->delete();

        return response()->json(['message' => 'تم فتح اليوم من جديد.']);
    }

    private function format(ClosedDay $day): array
    {
        return [
            'id'     => $day->id,
            'date'   => $day->closed_date->toDateString(),
            'reason' => $day->reason,
        ];
    }
}