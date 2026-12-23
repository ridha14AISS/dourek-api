<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Models\BookingWarning;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StatsController extends Controller
{
    /** EF15: الإحصائيات لمدى زمني (افتراضيًا آخر 30 يومًا) */
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to'   => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
        ]);

        $to   = $request->query('to', today()->toDateString());
        $from = $request->query('from', Carbon::parse($to)->subDays(29)->toDateString());

        // نستعمل DB::table حتى لا تتحول القيم إلى تعدادات
        $byStatus = DB::table('dossiers')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $byType = DB::table('dossiers')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->select('document_type', DB::raw('count(*) as total'))
            ->groupBy('document_type')
            ->pluck('total', 'document_type');

        $appointmentStats = DB::table('appointments')
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->whereBetween('time_slots.slot_date', [$from, $to])
            ->select('appointments.status', DB::raw('count(*) as total'))
            ->groupBy('appointments.status')
            ->pluck('total', 'status');

        // غيابات حُذفت ملفاتها تلقائيًا: تبقى محسوبة في الإحصائيات
        $appointmentStats[AppointmentStatus::Missed->value] = (int) ($appointmentStats[AppointmentStatus::Missed->value] ?? 0)
            + DB::table('booking_warnings')
                ->whereIn('reason', [BookingWarning::ABSENCE, BookingWarning::EXCUSED_ABSENCE])
                ->whereBetween('appointment_starts_at', [$from.' 00:00:00', $to.' 23:59:59'])
                ->count();

        $attended    = (int) ($appointmentStats[AppointmentStatus::Attended->value] ?? 0);
        $missed      = (int) ($appointmentStats[AppointmentStatus::Missed->value] ?? 0);
        $denominator = $attended + $missed;

        return response()->json([
            'period' => ['from' => $from, 'to' => $to],

            'dossiers' => [
                'total' => (int) $byStatus->sum(),
                'by_status' => collect(DossierStatus::cases())->map(fn ($s) => [
                    'value' => $s->value,
                    'label' => $s->label(),
                    'count' => (int) ($byStatus[$s->value] ?? 0),
                ])->values(),
                'by_document_type' => collect(DocumentType::cases())->map(fn ($t) => [
                    'value' => $t->value,
                    'label' => $t->label(),
                    'count' => (int) ($byType[$t->value] ?? 0),
                ])->values(),
            ],

            'appointments' => [
                'by_status' => collect(AppointmentStatus::cases())->map(fn ($s) => [
                    'value' => $s->value,
                    'label' => $s->label(),
                    'count' => (int) ($appointmentStats[$s->value] ?? 0),
                ])->values(),
                'attended'     => $attended,
                'missed'       => $missed,
                'absence_rate' => $denominator > 0 ? round($missed / $denominator * 100, 1) : 0,
            ],
        ]);
    }
}