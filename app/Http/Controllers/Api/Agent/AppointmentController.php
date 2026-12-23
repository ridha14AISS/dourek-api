<?php

namespace App\Http\Controllers\Api\Agent;

use App\Enums\ActivityAction;
use App\Enums\AppointmentStatus;
use App\Enums\DossierStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\DossierResource;
use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierStatusLog;
use App\Services\ActivityLogger;
use App\Services\OverdueCatchUp;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentController extends Controller
{
    /** EF08: مواعيد اليوم (إيداع واستلام) مرتبة حسب الساعة */
    public function index(Request $request, OverdueCatchUp $catchUp): AnonymousResourceCollection
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $catchUp->run(); // الغياب والجهوزية التي فاتت المجدول

        $date = $request->query('date', today()->toDateString());

        $appointments = Appointment::query()
            ->select('appointments.*')
            ->join('time_slots', 'time_slots.id', '=', 'appointments.time_slot_id')
            ->join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
            ->where('time_slots.slot_date', $date)
            ->orderBy('time_slots.start_time')
            ->orderByDesc('dossiers.is_student_priority')
            ->with(['dossier.citizen', 'timeSlot'])
            ->get();

        return AppointmentResource::collection($appointments);
    }

    /**
     * EF09: مسح رمز QR وتسجيل الحضور.
     * موعد إيداع: يُستقبَل الملف (تم الاستقبال) بعد فحص الوثائق الورقية عند الشباك.
     * موعد استلام: تُسلَّم الوثيقة الجاهزة للمواطن (تم التسليم).
     */
    public function checkIn(Request $request, ActivityLogger $activity): AppointmentResource
    {
        $data = $request->validate([
            'qr_token' => ['required', 'uuid'],
            'method'   => ['nullable', 'in:scan,manual'], // مسح الرمز أو تسجيل يدوي من نافذة الملف
        ]);
        $agent = $request->user();

        $activity->withContext(ActivityAction::CheckedIn, ['method' => $data['method'] ?? 'scan']);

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

            if ($appointment->isPickup() && $appointment->dossier->status !== DossierStatus::Ready) {
                $this->fail('الوثيقة ليست في حالة «جاهز للاستلام».');
            }

            $appointment->update([
                'status'        => AppointmentStatus::Attended,
                'checked_in_at' => now(),
                'checked_in_by' => $agent->id,
            ]);

            $appointment->isPickup()
                ? $appointment->dossier->changeStatus(DossierStatus::Delivered, $agent, 'تسليم الوثيقة للمواطن')
                : $appointment->dossier->changeStatus(DossierStatus::Received, $agent, 'مسح رمز QR');

            return $appointment->refresh()->load(['dossier.citizen', 'timeSlot']);
        });

        return AppointmentResource::make($appointment);
    }

    /**
     * إلغاء الغياب من العون أو المدير:
     * - mode = excuse   : عذر مقبول (يبقى الغياب لكن لا يُحتسب في العقوبة)
     * - mode = attended : خطأ في الوسم (المواطن حضر فعلًا، فيُصحَّح الموعد والملف)
     */
    public function revertAbsence(Request $request, Appointment $appointment, ActivityLogger $activity): DossierResource
    {
        $data = $request->validate([
            'mode'   => ['required', 'in:excuse,attended'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $activity->withContext(ActivityAction::AbsenceReverted, ['note' => $data['reason']]);

        $dossier = DB::transaction(function () use ($appointment, $data, $request) {
            $appt = Appointment::whereKey($appointment->id)
                ->lockForUpdate()
                ->with('timeSlot')
                ->firstOrFail();

            $dossier = $appt->dossier()
                ->lockForUpdate()
                ->with('citizen')
                ->firstOrFail();

            // خاص بمواعيد الإيداع: فوات موعد الاستلام لا يغيّر حالة الملف ولا يُعاقَب عليه
            if ($appt->isPickup() || $appt->status !== AppointmentStatus::Missed || $dossier->status !== DossierStatus::Absent) {
                throw ValidationException::withMessages([
                    'appointment' => ['الموعد أو الملف ليس في حالة غياب.'],
                ]);
            }

            if ($data['mode'] === 'excuse') {
                $appt->update(['excused_at' => now()]); // يبقى الملف absent ولا يُحتسب في العقوبة
            } else {
                // حماية RG02: لا يوجد ملف نشط آخر لنفس الوثيقة
                $hasActive = Dossier::where('citizen_id', $dossier->citizen_id)
                    ->where('document_type', $dossier->document_type->value)
                    ->where('id', '!=', $dossier->id)
                    ->whereIn('status', DossierStatus::activeValues())
                    ->exists();

                if ($hasActive) {
                    throw ValidationException::withMessages([
                        'appointment' => ['للمواطن موعد نشط آخر لنفس الوثيقة.'],
                    ]);
                }

                $appt->update([
                    'status'        => AppointmentStatus::Attended,
                    'checked_in_at' => now(),
                    'checked_in_by' => $request->user()->id,
                    'excused_at'    => null,
                ]);

                $dossier->update(['status' => DossierStatus::Received]);
            }

            DossierStatusLog::create([
                'dossier_id'  => $dossier->id,
                'from_status' => DossierStatus::Absent->value,
                'to_status'   => $dossier->status->value,
                'changed_by'  => $request->user()->id,
                'note'        => "إلغاء الغياب ({$data['mode']}): {$data['reason']}",
            ]);

            return $dossier->refresh()->load(['citizen', 'appointment.timeSlot', 'pickupAppointment.timeSlot']);
        });

        return DossierResource::make($dossier);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['qr_token' => [$message]]);
    }
}
