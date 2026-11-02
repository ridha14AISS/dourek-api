<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentController extends Controller
{
    /** EF08: مواعيد اليوم مرتبة حسب الساعة */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $date = $request->query('date', today()->toDateString());

        $appointments = Appointment::query()
            ->select('appointments.*')
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
            ->whereDate('time_slots.slot_date', $date)
            ->orderBy('time_slots.start_time')
            ->orderByDesc('dossiers.is_student_priority')
            ->with(['dossier.citizen', 'timeSlot'])
            ->get();

        return AppointmentResource::collection($appointments);
    }

    /** EF09: مسح رمز QR وتسجيل الحضور */
    public function checkIn(Request $request): AppointmentResource
    {
        $data = $request->validate(['qr_token' => ['required', 'uuid']]);
        $agent = $request->user();

        $appointment = DB::transaction(function () use ($data, $agent) {
            $appointment = Appointment::where('qr_token', $data['qr_token'])
                ->lockForUpdate()
                ->with(['dossier', 'timeSlot'])
                ->first();

            if (! $appointment) {
                $this->fail('رمز QR غير صالح.');
            }

            if ($appointment->status !== AppointmentStatus::Booked) {
                $this->fail('هذا الموعد لم يعد صالحًا للاستقبال (مستعمل أو ملغى أو فائت).');
            }

            if (! $appointment->timeSlot->slot_date->isToday()) {
                $this->fail('هذا الموعد ليس لهذا اليوم.');
            }

            $appointment->update([
                'status'        => AppointmentStatus::Attended,
                'checked_in_at' => now(),
                'checked_in_by' => $agent->id,
            ]);

            $appointment->dossier->changeStatus(DossierStatus::Received, $agent, 'مسح رمز QR');

            return $appointment->refresh()->load(['dossier.citizen', 'timeSlot']);
        });

        return AppointmentResource::make($appointment);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['qr_token' => [$message]]);
    }
}
