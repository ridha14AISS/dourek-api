<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ActivityAction;
use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Events\StaffActionPerformed;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\TimeSlot;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SlotController extends Controller
{
    /** عرض الفترات لمدى زمني (افتراضيًا من اليوم ولمدة 14 يومًا) */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to'   => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), ['after_or_equal:from'])],
        ]);

        $from = Carbon::parse($request->query('from', today()->toDateString()));
        $to   = Carbon::parse($request->query('to', $from->copy()->addDays(13)->toDateString()));

        if ($from->copy()->addDays(62)->lt($to)) {
            throw ValidationException::withMessages(['to' => ['المدى الأقصى للعرض 62 يومًا.']]);
        }

        $closed = ClosedDay::whereBetween('closed_date', [$from->toDateString(), $to->toDateString()])
            ->pluck('closed_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->all();

        $slots = TimeSlot::whereBetween('slot_date', [$from->toDateString(), $to->toDateString()])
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
            ->get();

        return response()->json([
            'data' => $slots->map(function ($slot) use ($closed) {
                $date = $slot->slot_date->toDateString();

                return [
                    'id'                => $slot->id,
                    'date'              => $date,
                    'start_time'        => substr($slot->start_time, 0, 5),
                    'end_time'          => substr($slot->end_time, 0, 5),
                    'capacity'          => $slot->capacity,
                    'priority_capacity' => (int) $slot->priority_capacity,
                    'booked'            => (int) $slot->booked_count,
                    'student_booked'    => (int) $slot->student_booked_count,
                    'priority_released' => $slot->isPriorityReleased(),
                    'remaining'         => max(0, $slot->capacity - (int) $slot->booked_count),
                    'is_closed'         => in_array($date, $closed, true),
                ];
            })->values(),
        ]);
    }

    /** EF12: توليد الفترات بالجملة، مع حصة التلاميذ، وخيار تطبيقها على الموجود */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date_from'         => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'date_to'           => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'start_time'        => ['required', 'date_format:H:i'],
            'end_time'          => ['required', 'date_format:H:i', 'after:start_time'],
            'slot_minutes'      => ['required', 'integer', 'in:10,15,20,30,45,60'],
            'capacity'          => ['required', 'integer', 'min:1', 'max:100'],
            'priority_capacity' => ['nullable', 'integer', 'min:0', 'lte:capacity'],
            'update_existing'   => ['nullable', 'boolean'],
            'skip_days'         => ['nullable', 'array'],
            'skip_days.*'       => ['integer', 'between:0,6'],
        ], [
            'priority_capacity.lte' => 'حصة التلاميذ لا تتجاوز عدد الأماكن الكلي.',
        ]);

        $from = Carbon::parse($data['date_from']);
        $to   = Carbon::parse($data['date_to']);

        if ($from->copy()->addDays(62)->lt($to)) {
            throw ValidationException::withMessages(['date_to' => ['المدى الأقصى للتوليد 62 يومًا.']]);
        }

        $skip     = $data['skip_days'] ?? [5, 6]; // الجمعة والسبت
        $minutes  = (int) $data['slot_minutes'];
        $capacity = (int) $data['capacity'];
        $priority = (int) ($data['priority_capacity'] ?? 0);
        $now      = now();
        $rows     = [];
        $dates    = [];
        $times    = [];

        for ($day = $from->copy(); $day->lte($to); $day = $day->copy()->addDay()) {
            if (in_array($day->dayOfWeek, $skip, true)) {
                continue;
            }

            $dates[] = $day->toDateString();
            $cursor  = $day->copy()->setTimeFromTimeString($data['start_time']);
            $end     = $day->copy()->setTimeFromTimeString($data['end_time']);

            while ($cursor->copy()->addMinutes($minutes)->lte($end)) {
                if (count($dates) === 1) {
                    $times[] = $cursor->format('H:i:s'); // الساعات نفسها في كل الأيام
                }

                $rows[] = [
                    'slot_date'         => $day->toDateString(),
                    'start_time'        => $cursor->format('H:i:s'),
                    'end_time'          => $cursor->copy()->addMinutes($minutes)->format('H:i:s'),
                    'capacity'          => $capacity,
                    'priority_capacity' => $priority,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ];

                $cursor = $cursor->copy()->addMinutes($minutes);
            }
        }

        $updated = 0;

        // نحدّث الحصة للفترات الموجودة قبل إنشاء الجديدة (فلا تُحتسب الجديدة ضمن المحدَّث)
        if (! empty($data['update_existing']) && $dates && $times) {
            $updated = TimeSlot::whereIn('slot_date', $dates)
                ->whereIn('start_time', $times)
                ->update(['priority_capacity' => DB::raw('LEAST('.$priority.', capacity)')]);
        }

        $created = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $created += TimeSlot::insertOrIgnore($chunk);
        }

        StaffActionPerformed::dispatch(ActivityAction::SlotsGenerated, null, [
            'date_from' => $data['date_from'],
            'date_to'   => $data['date_to'],
            'hours'     => $data['start_time'].' - '.$data['end_time'],
            'capacity'  => $capacity,
            'priority_capacity' => $priority,
            'created'   => $created,
            'updated'   => $updated,
        ]);

        return response()->json([
            'created' => $created,
            'skipped' => count($rows) - $created, // فترات موجودة مسبقًا بنفس التاريخ والساعة
            'updated' => $updated,                // فترات موجودة عُدّلت حصتها
        ], 201);
    }

    /** تعديل عدد الأماكن وحصة التلاميذ (الصفر يخفي الفترة عن الحجز) */
    public function update(Request $request, TimeSlot $slot): JsonResponse
    {
        $data = $request->validate([
            'capacity'          => ['required', 'integer', 'min:0', 'max:100'],
            'priority_capacity' => ['nullable', 'integer', 'min:0', 'lte:capacity'],
        ], [
            'priority_capacity.lte' => 'حصة التلاميذ لا يمكن أن تتجاوز السعة الكلية للفترة.',
        ]);

        $slot = DB::transaction(function () use ($slot, $data) {
            $locked = TimeSlot::whereKey($slot->id)->lockForUpdate()->firstOrFail();

            // قراءة مقفلة: نرى آخر الحجوزات المثبتة
            $occupied = Appointment::where('time_slot_id', $locked->id)
                ->whereIn('status', AppointmentStatus::occupyingValues())
                ->lockForUpdate()
                ->pluck('id')
                ->count();

            if ((int) $data['capacity'] < $occupied) {
                throw ValidationException::withMessages([
                    'capacity' => ["لا يمكن تقليل الأماكن إلى أقل من عدد المحجوز ({$occupied})."],
                ]);
            }

            $newCap  = (int) $data['capacity'];
            $newPrio = array_key_exists('priority_capacity', $data) && $data['priority_capacity'] !== null
                ? (int) $data['priority_capacity']
                : min((int) $locked->priority_capacity, $newCap);

            $before = ['capacity' => (int) $locked->capacity, 'priority_capacity' => (int) $locked->priority_capacity];

            $locked->update([
                'capacity'          => $newCap,
                'priority_capacity' => min($newPrio, $newCap),
            ]);

            StaffActionPerformed::dispatch(ActivityAction::SlotUpdated, $locked, [
                'old_capacity' => $before['capacity'],
                'new_capacity' => (int) $locked->capacity,
                'old_priority_capacity' => $before['priority_capacity'],
                'new_priority_capacity' => (int) $locked->priority_capacity,
            ]);

            return $locked;
        });

        return response()->json([
            'id'                => $slot->id,
            'capacity'          => $slot->capacity,
            'priority_capacity' => $slot->priority_capacity,
        ]);
    }

    /** حذف فترة لا مواعيد عليها إطلاقًا */
    public function destroy(TimeSlot $slot): JsonResponse
    {
        if ($slot->appointments()->exists()) {
            throw ValidationException::withMessages([
                'slot' => ['لا يمكن حذف فترة لها مواعيد مسجلة. قلّل أماكنها أو أغلق اليوم.'],
            ]);
        }

        $slot->delete();

        StaffActionPerformed::dispatch(ActivityAction::SlotDeleted, $slot);

        return response()->json(['message' => 'تم حذف الفترة.']);
    }
}
