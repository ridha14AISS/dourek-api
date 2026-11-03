<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Models\TimeSlot;
use App\Models\WaitlistEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WaitlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $entries = WaitlistEntry::where('user_id', $request->user()->id)
            ->with('timeSlot')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (WaitlistEntry $entry) => [
                'id'           => $entry->id,
                'time_slot_id' => $entry->time_slot_id,
                'status'       => $entry->status,
                'offered_at'   => $entry->offered_at?->toIso8601String(),
                'date'         => $entry->timeSlot?->slot_date?->toDateString(),
                'start_time'   => $entry->timeSlot ? substr($entry->timeSlot->start_time, 0, 5) : null,
                'end_time'     => $entry->timeSlot ? substr($entry->timeSlot->end_time, 0, 5) : null,
            ]);

        return response()->json(['data' => $entries]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'time_slot_id' => ['required', 'integer', 'exists:time_slots,id'],
        ]);

        $slot = TimeSlot::findOrFail((int) $data['time_slot_id']);

        if ($slot->slot_date->lt(today()->addDay())) {
            throw ValidationException::withMessages([
                'time_slot_id' => ['لا يمكن الانضمام إلى قائمة الانتظار لفترة في اليوم نفسه أو في تاريخ سابق.'],
            ]);
        }

        $entry = WaitlistEntry::updateOrCreate(
            [
                'user_id'      => $request->user()->id,
                'time_slot_id' => $slot->id,
            ],
            [
                'status'     => 'waiting',
                'offered_at' => null,
            ]
        );

        return response()->json([
            'message' => 'تم تسجيلك في قائمة الانتظار لهذه الفترة، وسنُشعرك فور توفّر مقعد شاغر.',
            'data'    => [
                'id'           => $entry->id,
                'time_slot_id' => $entry->time_slot_id,
                'status'       => $entry->status,
            ],
        ], 201);
    }

    public function destroy(Request $request, WaitlistEntry $waitlistEntry): JsonResponse
    {
        abort_unless($waitlistEntry->user_id === $request->user()->id, 404);

        $waitlistEntry->delete();

        return response()->json(['message' => 'تمت إزالتك من قائمة الانتظار.']);
    }
}

