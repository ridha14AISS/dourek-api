<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AppointmentController extends Controller
{
    public function cancel(Request $request, Appointment $appointment, BookingService $booking): AppointmentResource
    {
        $this->ensureOwner($request, $appointment);

        $cancelled = $booking->cancel($appointment, $request->user());

        return AppointmentResource::make($cancelled)->additional(['warning' => $this->warningPayload($request->user(), $booking)]);
    }

    /** إنذار الإلغاء المتأخر (إن سُجّل) كما يعرضه الموقع للمواطن */
    private function warningPayload(\App\Models\User $citizen, BookingService $booking): ?array
    {
        if (! $booking->lastWarning) {
            return null;
        }

        return [
            'count'         => $citizen->strikes()->count(),
            'max'           => \App\Models\User::penaltyPolicy()['max_absences'],
            'blocked_until' => $citizen->bookingBlockedUntil()?->toIso8601String(),
        ];
    }

    /**
     * عرض صفحة تأكيد الإلغاء عند فتح الرابط الموقّع عبر GET:
     * لا يُنفّذ أي تعديل عند طلب GET لحماية الموعد من برامج فحص الروابط والمعاينة التلقائية.
     */
    public function showCancelSignedConfirmation(Request $request, Appointment $appointment): Response
    {
        $appointment->loadMissing(['dossier.citizen', 'timeSlot']);
        $canCancel = $appointment->status === AppointmentStatus::Booked && ! $appointment->startsAt()->isPast();

        return response()->view('appointments.cancel-confirm', [
            'appointment' => $appointment,
            'actionUrl'   => $request->fullUrl(),
            'canCancel'   => $canCancel,
            'cancelled'   => false,
            // تنبيه قبل التأكيد: إلغاء موعد إيداع قبل أقل من 24 ساعة يُسجَّل إنذارًا
            'late'        => $canCancel && app(BookingService::class)->isLateCancellation($appointment),
            'warned'      => false,
        ]);
    }

    /**
     * تنفيذ إلغاء الموعد فعليًا عبر طلب POST موقّع فقط (من زر التأكيد أو من زر جرس الإشعارات).
     */
    public function cancelSigned(Request $request, Appointment $appointment, BookingService $booking): JsonResponse|Response
    {
        $appointment->loadMissing('dossier.citizen');
        $citizen = $appointment->dossier?->citizen;
        abort_unless($citizen, 404);

        // نفس منطق الإلغاء من «فضائي»: حذف ملف الإيداع، وإنذار عند الإلغاء المتأخر
        $cancelled = $booking->cancel($appointment, $citizen, 'إلغاء من المواطن عبر رابط التذكير');
        $warning   = $this->warningPayload($citizen, $booking);

        if (! $request->expectsJson() && ! str_contains((string) $request->header('Accept'), 'application/json')) {
            return response()->view('appointments.cancel-confirm', [
                'appointment' => $cancelled,
                'actionUrl'   => $request->fullUrl(),
                'canCancel'   => false,
                'cancelled'   => true,
                'late'        => false,
                'warned'      => (bool) $warning,
            ]);
        }

        return response()->json([
            'message' => $cancelled->isPickup()
                ? 'تم إلغاء موعد الاستلام. وثيقتك ما زالت جاهزة.'
                : 'تم إلغاء الموعد وحذف الملف، وأُتيح المقعد للمنتظرين.',
            'data'    => AppointmentResource::make($cancelled),
            'warning' => $warning,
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
