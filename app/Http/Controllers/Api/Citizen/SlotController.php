<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\TimeSlotResource;
use App\Models\TimeSlot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SlotController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date'    => ['nullable', 'date_format:Y-m-d'],
            'student' => ['nullable', 'boolean'],
        ]);

        $student = $request->boolean('student');

        $slots = TimeSlot::available()
            ->where('slot_date', '<=', now()->addDays(30)->toDateString())
            ->when($request->query('date'), fn ($q, $date) => $q->where('slot_date', $date))
            ->withCount([
                'appointments as booked_count' => fn ($q) =>
                    $q->whereIn('status', AppointmentStatus::occupyingValues()),
                'appointments as student_booked_count' => fn ($q) =>
                    $q->whereIn('status', AppointmentStatus::occupyingValues())
                        ->where('kind', AppointmentKind::Deposit->value) // مواعيد الاستلام خارج حصة التلاميذ
                        ->whereHas('dossier', fn ($d) => $d->where('is_student_priority', true)),
            ])
            ->orderBy('slot_date')
            ->orderBy('start_time')
            ->get()
            // الفترة تُعرض فقط إذا بقي فيها مكان متاح لهذا الطالب (عادي أو تلميذ)
            ->filter(fn ($slot) => $slot->remainingFor(
                (int) $slot->booked_count,
                (int) $slot->student_booked_count,
                $student
            ) > 0)
            ->values();

        return TimeSlotResource::collection($slots);
    }
}
