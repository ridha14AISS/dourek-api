<?php

namespace App\Services;

use App\Enums\ActivityAction;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\TimeSlot;
use App\Models\User;
use App\Notifications\AppointmentCancelledByClosure;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class DayClosureService
{
    /**
     * @return array{closed_day: ClosedDay, cancelled: int}
     */
    public function __construct(private BookingService $booking) {}

    public function close(Carbon $date, ?string $reason, bool $cancelAppointments, User $admin): array
    {
        $day = $date->toDateString();

        $result = DB::transaction(function () use ($day, $reason, $cancelAppointments, $admin) {
            // قفل فترات اليوم أولًا (كما يفعل الحجز): يمنع حجزًا متزامنًا أثناء الإغلاق
            TimeSlot::where('slot_date', $day)->lockForUpdate()->pluck('id');

            if (ClosedDay::where('closed_date', $day)->lockForUpdate()->first()) {
                $this->fail('date', 'هذا اليوم مغلق مسبقًا.');
            }

            $booked = Appointment::where('status', AppointmentStatus::Booked->value)
                ->whereHas('timeSlot', fn ($q) => $q->where('slot_date', $day))
                ->lockForUpdate()
                ->with(['dossier.user', 'timeSlot']) // 'user' = اسم علاقة الملف بالمواطن
                ->get();

            if ($booked->isNotEmpty() && ! $cancelAppointments) {
                $this->fail(
                    'cancel_appointments',
                    "يوجد {$booked->count()} موعدًا محجوزًا في هذا اليوم. أعد الطلب مع cancel_appointments=true لإلغائها."
                );
            }

            app(ActivityLogger::class)->withContext(ActivityAction::DayClosed, ['cancelled_appointments' => $booked->count()]);

            $closedDay = ClosedDay::create(['closed_date' => $day, 'reason' => $reason]);

            $note = 'إلغاء إداري: إغلاق اليوم' . ($reason ? " ({$reason})" : '');

            foreach ($booked as $appointment) {
                $appointment->update(['status' => AppointmentStatus::Cancelled]);
                // إيداع: يُحذف الملف نهائيًا. استلام: تبقى الوثيقة جاهزة ويحجز المواطن موعدًا آخر
                $this->booking->afterCancellation($appointment, $admin, $note);
                $this->booking->discardCancelledDeposit($appointment);
            }

            return ['closed_day' => $closedDay, 'booked' => $booked];
        });

        // بعد نجاح المعاملة: إخبار المواطنين (فشل إشعار لا يُلغي الإغلاق).
        // النسخ في الذاكرة ما زالت تحمل بيانات الملف المحذوف (النوع ورقم الوصل) لنص الإشعار.
        foreach ($result['booked'] as $appointment) {
            try {
                $appointment->dossier->user?->notify( // نفس الاسم هنا
                    new AppointmentCancelledByClosure($appointment, $reason)
                );
            } catch (Throwable $e) {
                report($e);
            }
        }

        return [
            'closed_day' => $result['closed_day'],
            'cancelled'  => $result['booked']->count(),
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}