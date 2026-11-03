<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Events\AppointmentCancelled;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentController extends Controller
{
    public function cancel(Request $request, Appointment $appointment, BookingService $booking): AppointmentResource
    {
        $this->ensureOwner($request, $appointment);

        return AppointmentResource::make($booking->cancel($appointment, $request->user()));
    }

    /**
     * إلغاء الموعد بضغطة واحدة عبر الرابط الموقّع المرسل في التذكير.
     */
    public function cancelSigned(Request $request, Appointment $appointment): JsonResponse
    {
        $cancelled = DB::transaction(function () use ($appointment) {
            $appt = Appointment::whereKey($appointment->id)
                ->lockForUpdate()
                ->with(['dossier.citizen', 'timeSlot'])
                ->firstOrFail();

            if ($appt->status !== AppointmentStatus::Booked) {
                throw ValidationException::withMessages([
                    'appointment' => ['لا يمكن إلغاء هذا الموعد في حالته الحالية.'],
                ]);
            }

            if ($appt->startsAt()->isPast()) {
                throw ValidationException::withMessages([
                    'appointment' => ['لا يمكن إلغاء موعد بدأ أو فات وقته.'],
                ]);
            }

            $appt->update(['status' => AppointmentStatus::Cancelled]);
            $appt->dossier->changeStatus(
                DossierStatus::Cancelled,
                $appt->dossier->citizen,
                'إلغاء من المواطن عبر رابط التذكير'
            );

            return $appt->refresh()->load(['dossier', 'timeSlot']);
        });

        AppointmentCancelled::dispatch($cancelled);

        return response()->json([
            'message' => 'تم إلغاء الموعد بنجاح وإتاحة المقعد للمنتظرين.',
            'data'    => AppointmentResource::make($cancelled),
        ]);
    }

    public function reschedule(Request $request, Appointment $appointment, BookingService $booking): AppointmentResource
    {
        $this->ensureOwner($request, $appointment);

        $data = $request->validate([
            'time_slot_id' => ['required', 'integer', 'exists:time_slots,id'],
        ]);

        return AppointmentResource::make(
            $booking->reschedule($appointment, (int) $data['time_slot_id'], $request->user())
        );
    }

    private function ensureOwner(Request $request, Appointment $appointment): void
    {
        abort_unless($appointment->dossier->citizen_id === $request->user()->id, 404);
    }
}
