<?php

namespace App\Http\Controllers\Api\Citizen;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Services\BookingService;
use Illuminate\Http\Request;

class AppointmentController extends Controller
{
    public function cancel(Request $request, Appointment $appointment, BookingService $booking): AppointmentResource
    {
        $this->ensureOwner($request, $appointment);

        return AppointmentResource::make($booking->cancel($appointment, $request->user()));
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