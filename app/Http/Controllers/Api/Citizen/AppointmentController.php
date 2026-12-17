<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\AppointmentStatus;
use App\Events\AppointmentCancelled;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
     * عرض صفحة تأكيد الإلغاء عند فتح الرابط الموقّع عبر GET:
     * لا يُنفّذ أي تعديل عند طلب GET لحماية الموعد من برامج فحص الروابط والمعاينة التلقائية.
     */
    public function showCancelSignedConfirmation(Request $request, Appointment $appointment): Response
    {
        $appointment->loadMissing(['dossier.citizen', 'timeSlot']);

        return response()->view('appointments.cancel-confirm', [
            'appointment' => $appointment,
            'actionUrl'   => $request->fullUrl(),
            'canCancel'   => $appointment->status === AppointmentStatus::Booked && ! $appointment->startsAt()->isPast(),
            'cancelled'   => false,
        ]);
    }

    /**
     * تنفيذ إلغاء الموعد فعليًا عبر طلب POST موقّع فقط (من زر التأكيد أو من زر جرس الإشعارات).
     */
    public function cancelSigned(Request $request, Appointment $appointment, BookingService $booking): JsonResponse|Response
    {
        $cancelled = DB::transaction(function () use ($appointment, $booking) {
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
            $booking->afterCancellation($appt, $appt->dossier->citizen, 'إلغاء من المواطن عبر رابط التذكير');

            $appt->refresh()->load(['dossier.citizen', 'timeSlot']);
            $booking->discardCancelledDeposit($appt); // موعد الإيداع: يُحذف الملف نهائيًا

            return $appt;
        });

        AppointmentCancelled::dispatch($cancelled);

        if (! $request->expectsJson() && ! str_contains((string) $request->header('Accept'), 'application/json')) {
            return response()->view('appointments.cancel-confirm', [
                'appointment' => $cancelled,
                'actionUrl'   => $request->fullUrl(),
                'canCancel'   => false,
                'cancelled'   => true,
            ]);
        }

        return response()->json([
            'message' => $cancelled->isPickup()
                ? 'تم إلغاء موعد الاستلام. وثيقتك ما زالت جاهزة.'
                : 'تم إلغاء الموعد وحذف الملف، وأُتيح المقعد للمنتظرين.',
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
