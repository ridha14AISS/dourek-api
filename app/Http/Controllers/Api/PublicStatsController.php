<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\TimeSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** أرقام عامة للصفحة الرئيسية (بلا بيانات شخصية)، تُخزَّن مؤقتًا 5 دقائق */
class PublicStatsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $data = Cache::remember('public-stats', 300, function () {
            $weekEnd = now()->addDays(7)->toDateString();

            $slots = TimeSlot::available()
                ->whereDate('slot_date', '<=', $weekEnd)
                ->withCount([
                    'appointments as booked_count' => fn ($q) => $q->whereIn('status', AppointmentStatus::occupyingValues()),
                ])
                ->orderBy('slot_date')
                ->orderBy('start_time')
                ->get();

            $next = $slots->first();

            return [
                'seats_this_week' => (int) $slots->sum(fn ($s) => max(0, $s->capacity - (int) $s->booked_count)),
                'next_slot'       => $next ? [
                    'date'       => $next->slot_date->toDateString(),
                    'start_time' => substr($next->start_time, 0, 5),
                ] : null,
                'served_30d'      => Appointment::where('status', AppointmentStatus::Attended->value)
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->count(),
                'ready_30d'       => Dossier::where('status', DossierStatus::Ready->value)
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->count(),
            ];
        });

        return response()->json(['data' => $data]);
    }
}
