<?php

namespace App\Services;

use App\Support\Algeria;
use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Events\AppointmentCancelled;
use App\Models\Appointment;
use App\Models\BookingWarning;
use App\Models\ClosedDay;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\LateCancellationWarning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingService
{
    /**
     * إنشاء الملف وحجز موعد الإيداع في معاملة واحدة.
     * لا تُرفع وثائق: المواطن يحضرها يوم الموعد (القائمة من DocumentRequirements).
     */
    public function book(User $citizen, array $data): Appointment
    {
        return DB::transaction(function () use ($citizen, $data) {
            // قفل المواطن (أول عملية في المعاملة): يمنع طلبين متزامنين من تجاوز RG02
            $citizen = User::whereKey($citizen->id)->lockForUpdate()->first();

            // بيانات الميلاد تأتي من الحساب (تُدخل مرة واحدة)
            if (! $citizen->hasBirthData()) {
                $this->fail('profile', 'أكمل تاريخ ومكان ميلادك في حسابك قبل الحجز.');
            }
            if (! $citizen->hasResidence()) {
                $this->fail('profile', 'اختر ولايتك وبلديتك في حسابك قبل الحجز.');
            }

            // سياسة الإنذارات: الغياب غير المعذور والإلغاء المتأخر يُحتسبان معًا
            if ($blockedUntil = $citizen->bookingBlockedUntil()) {
                $this->fail(
                    'time_slot_id',
                    'تم تعليق الحجز مؤقتًا حتى تاريخ ' . $blockedUntil->format('Y-m-d') . ' بسبب تكرار الإنذارات (غياب عن المواعيد أو إلغاء متأخر).'
                );
            }

            $type   = DocumentType::from($data['document_type']);
            $reason = RequestReason::from($data['reason']);

            // أولوية التلميذ المقبل على شهادة التعليم المتوسط: بطاقة التعريف لأول مرة فقط
            $isStudent = ! empty($data['is_student']) && DocumentRequirements::studentEligible($type, $reason);

            // RG02: موعد نشط واحد فقط لكل نوع وثيقة
            $hasActive = Dossier::where('citizen_id', $citizen->id)
                ->where('document_type', $type->value)
                ->whereIn('status', DossierStatus::activeValues())
                ->exists();

            if ($hasActive) {
                $this->fail('document_type', 'لديك موعد نشط لنفس الوثيقة، ألغِه أو انتظر انتهاءه.');
            }

            $slot = $this->lockBookableSlot((int) $data['time_slot_id'], $isStudent);

            $dossier = Dossier::create([
                'citizen_id'          => $citizen->id,
                'document_type'       => $type,
                'reason'              => $reason,
                'is_student_priority' => $isStudent,
                'birth_date'          => $citizen->birth_date,
                'birth_place'         => $citizen->birth_place,
                'address'             => Algeria::addressFor((int) $citizen->commune_id) ?? "{$citizen->commune_name}، ولاية {$citizen->wilaya_name}",
                'status'              => DossierStatus::Waiting,
            ]);

            $dossier->update([
                'receipt_number' => sprintf('DRK-%s-%06d', now()->format('Y'), $dossier->id),
            ]);

            // أول حجز يقفل بيانات الميلاد؛ بعدها يصحّحها العون فقط
            if (! $citizen->birthLocked()) {
                $citizen->forceFill(['birth_locked_at' => now()])->save();
            }

            $appointment = Appointment::create([
                'dossier_id'   => $dossier->id,
                'kind'         => AppointmentKind::Deposit,
                'time_slot_id' => $slot->id,
                'status'       => AppointmentStatus::Booked,
                'qr_token'     => (string) Str::uuid(),
            ]);

            $dossier->logs()->create([
                'from_status' => null,
                'to_status'   => DossierStatus::Waiting->value,
                'changed_by'  => $citizen->id,
                'note'        => 'إنشاء الطلب وحجز الموعد',
            ]);

            // إذا كان المواطن مسجلًا في قائمة الانتظار لهذه الفترة، نعتبر طلبه مُلبّى
            WaitlistEntry::where('user_id', $citizen->id)
                ->where('time_slot_id', $slot->id)
                ->delete();

            return $appointment->load(['dossier', 'timeSlot']);
        });
    }

    /**
     * حجز موعد استلام الوثيقة الجاهزة.
     * لا تطبَّق عليه عقوبة الغياب المتكرر ولا حصة التلاميذ: الوثيقة منجزة وتسليمها حق للمواطن.
     * موعد استلام فائت أو ملغى يُعاد حجزه على السطر نفسه (موعد واحد من كل نوع لكل ملف).
     */
    public function bookPickup(Dossier $dossier, int $slotId, User $citizen): Appointment
    {
        return DB::transaction(function () use ($dossier, $slotId, $citizen) {
            $dossier = Dossier::whereKey($dossier->id)->lockForUpdate()->firstOrFail();

            if ($dossier->status !== DossierStatus::Ready) {
                $this->fail('dossier', 'لا يمكن حجز موعد الاستلام إلا بعد أن تصبح وثيقتك جاهزة.');
            }

            $existing = Appointment::where('dossier_id', $dossier->id)
                ->where('kind', AppointmentKind::Pickup->value)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status === AppointmentStatus::Booked) {
                $this->fail('dossier', 'لديك موعد استلام محجوز لهذه الوثيقة. يمكنك تأجيله أو إلغاؤه.');
            }

            $slot = $this->lockBookableSlot($slotId);

            $attributes = [
                'time_slot_id'    => $slot->id,
                'status'          => AppointmentStatus::Booked,
                'qr_token'        => (string) Str::uuid(),
                'checked_in_at'   => null,
                'checked_in_by'   => null,
                'excused_at'      => null,
                'reminded_24h_at' => null,
                'reminded_2h_at'  => null,
            ];

            if ($existing) {
                $existing->update($attributes);
                $appointment = $existing;
            } else {
                $appointment = Appointment::create($attributes + [
                    'dossier_id' => $dossier->id,
                    'kind'       => AppointmentKind::Pickup,
                ]);
            }

            $dossier->logs()->create([
                'from_status' => DossierStatus::Ready->value,
                'to_status'   => DossierStatus::Ready->value,
                'changed_by'  => $citizen->id,
                'note'        => 'حجز موعد استلام الوثيقة',
            ]);

            WaitlistEntry::where('user_id', $citizen->id)
                ->where('time_slot_id', $slot->id)
                ->delete();

            return $appointment->refresh()->load(['dossier', 'timeSlot']);
        });
    }

    /** الإنذار الذي سجّله آخر إلغاء (أو null)، ليعرضه المتحكم للمواطن */
    public ?BookingWarning $lastWarning = null;

    /**
     * إلغاء المواطن لموعده، في أي وقت قبل بدايته (RG07).
     * - موعد الإيداع: يُحذف الملف نهائيًا؛ وإن كان الإلغاء متأخرًا (أقل من 24 ساعة) يُسجَّل إنذار
     *   يُحتسب مع الغيابات (3 خلال 6 أشهر = منع الحجز 14 يومًا) ويُرسل إشعار بذلك.
     * - موعد الاستلام: تبقى الوثيقة جاهزة، بلا إنذار.
     */
    public function cancel(Appointment $appointment, User $citizen, string $note = 'إلغاء من طرف المواطن'): Appointment
    {
        $this->lastWarning = null;

        [$cancelled, $warning] = DB::transaction(function () use ($appointment, $citizen, $note) {
            $appointment = $this->lockModifiable($appointment->id);
            $warning = $this->isLateCancellation($appointment)
                ? BookingWarning::create([
                    'user_id'               => $citizen->id,
                    'reason'                => 'late_cancellation',
                    'appointment_starts_at' => $appointment->timeSlot->startsAt(),
                    'document_type'         => $appointment->dossier->document_type->value,
                    'receipt_number'        => $appointment->dossier->receipt_number,
                ])
                : null;

            $appointment->update(['status' => AppointmentStatus::Cancelled]);
            $this->afterCancellation($appointment, $citizen, $warning ? "{$note} (إلغاء متأخر: إنذار)" : $note);

            $appointment->refresh()->load(['dossier', 'timeSlot']);
            $this->discardCancelledDeposit($appointment);

            return [$appointment, $warning];
        });

        AppointmentCancelled::dispatch($cancelled);

        if ($warning) {
            $this->lastWarning = $warning;

            // بعد نجاح المعاملة: تعثّر الإشعار لا يُلغي الإلغاء
            try {
                $citizen->notify(new LateCancellationWarning($warning));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $cancelled;
    }

    /** إلغاء موعد إيداع قبل أقل من late_cancel_hours من وقته */
    public function isLateCancellation(Appointment $appointment): bool
    {
        return ! $appointment->isPickup()
            && $appointment->timeSlot->startsAt()->lt(now()->addHours((int) config('appointments.late_cancel_hours', 24)));
    }

    /** تأجيل الموعد إلى فترة أخرى في أي وقت قبل بدايته، بلا إنذار (RG07 + RG03 + RG04) */
    public function reschedule(Appointment $appointment, int $newSlotId, User $citizen): Appointment
    {
        return DB::transaction(function () use ($appointment, $newSlotId, $citizen) {
            $appointment = $this->lockModifiable($appointment->id);

            if ($appointment->time_slot_id === $newSlotId) {
                $this->fail('time_slot_id', 'اختر فترة مختلفة عن فترتك الحالية.');
            }

            $student = ! $appointment->isPickup() && (bool) $appointment->dossier->is_student_priority;
            $newSlot = $this->lockBookableSlot($newSlotId, $student);

            // رمز QR يبقى نفسه: الوصل المطبوع سابقًا يظل صالحًا للموعد الجديد
            $appointment->update([
                'time_slot_id'    => $newSlot->id,
                'reminded_24h_at' => null,
                'reminded_2h_at'  => null,
            ]);

            $status = $appointment->dossier->status->value;
            $appointment->dossier->logs()->create([
                'from_status' => $status,
                'to_status'   => $status,
                'changed_by'  => $citizen->id,
                'note'        => $appointment->isPickup() ? 'تأجيل موعد الاستلام' : 'تأجيل الموعد',
            ]);

            return $appointment->refresh()->load(['dossier', 'timeSlot']);
        });
    }

    /**
     * ما يحدث للملف بعد إلغاء موعده:
     * إلغاء موعد الإيداع يلغي الطلب كله، أما إلغاء موعد الاستلام فيُبقي الوثيقة «جاهزة» ليُحجز غيره.
     */
    /**
     * المواطن ألغى موعد الإيداع: الملف لم يُودَع بعد، فيُحذف نهائيًا بمواعيده وسجله وإشعاراته
     * بدل أن يبقى «ملغى» في قائمته. يُستدعى داخل معاملة الإلغاء بعد تحميل dossier و timeSlot،
     * فتبقى النسخة في الذاكرة صالحة للرد وللحدث AppointmentCancelled (قائمة الانتظار).
     */
    public function discardCancelledDeposit(Appointment $appointment): bool
    {
        $dossier = $appointment->dossier;

        if ($appointment->isPickup() || ! $dossier || $dossier->status !== DossierStatus::Cancelled) {
            return false;
        }

        app(DossierPurger::class)->purge($dossier);

        return true;
    }

    public function afterCancellation(Appointment $appointment, ?User $actor, string $note): void
    {
        $dossier = $appointment->dossier;

        if ($appointment->isPickup()) {
            $dossier->logs()->create([
                'from_status' => $dossier->status->value,
                'to_status'   => $dossier->status->value,
                'changed_by'  => $actor?->id,
                'note'        => "{$note} (موعد الاستلام)",
            ]);

            return;
        }

        $dossier->changeStatus(DossierStatus::Cancelled, $actor, $note);
    }

    /** قفل الفترة والتحقق من صلاحيتها للحجز (RG03 + RG04 + أيام العطل + الأماكن + حصة التلاميذ) */
    private function lockBookableSlot(int $slotId, bool $student = false): TimeSlot
    {
        $slot = TimeSlot::whereKey($slotId)->lockForUpdate()->first();

        if (! $slot) {
            $this->fail('time_slot_id', 'الفترة غير موجودة.');
        }

        // RG04: من الغد فصاعدًا
        if ($slot->slot_date->lt(today()->addDay())) {
            $this->fail('time_slot_id', 'الحجز يبدأ من الغد، ولا يمكن الحجز في اليوم نفسه أو في تاريخ سابق.');
        }

        if (ClosedDay::where('closed_date', $slot->slot_date->toDateString())->lockForUpdate()->first()) {
            $this->fail('time_slot_id', 'هذا اليوم مغلق.');
        }

        // RG03 + شرط الأماكن. القراءة المقفلة (FOR UPDATE) ضرورية: القراءة العادية
        // داخل المعاملة قد ترى نسخة قديمة وتفوّت حجزًا أُكمل قبل لحظات.
        // العدّان (الكلي وحجوزات التلاميذ) يخرجان من قراءة مقفلة واحدة: لا نسخة قديمة ولا سباق بينهما.
        // مواعيد الاستلام تشغل أماكن الفترة نفسها (الشباك واحد) لكنها لا تُحسب من حصة التلاميذ.
        $rows = Appointment::query()
            ->join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
            ->where('appointments.time_slot_id', $slot->id)
            ->whereIn('appointments.status', AppointmentStatus::occupyingValues())
            ->lockForUpdate()
            ->get(['appointments.id', 'appointments.kind', 'dossiers.is_student_priority']);

        $occupied        = $rows->count();
        $studentOccupied = $rows->filter(
            fn ($row) => $row->kind === AppointmentKind::Deposit && (bool) $row->is_student_priority
        )->count();

        if ($occupied >= $slot->capacity) {
            $this->fail('time_slot_id', 'امتلأت هذه الفترة، اختر فترة أخرى.');
        }

        // أماكن حصة التلاميذ لا يأخذها غيرهم حتى 48 ساعة قبل الموعد
        if ($slot->remainingFor($occupied, $studentOccupied, $student) <= 0) {
            $this->fail('time_slot_id', 'الأماكن المتبقية في هذه الفترة محجوزة للتلاميذ المقبلين على شهادة التعليم المتوسط. اختر فترة أخرى.');
        }

        return $slot;
    }

    /** قفل الموعد والتحقق أنه قابل للإلغاء أو التأجيل */
    private function lockModifiable(int $appointmentId): Appointment
    {
        $appointment = Appointment::whereKey($appointmentId)
            ->lockForUpdate()
            ->with(['dossier', 'timeSlot'])
            ->firstOrFail();

        // موعد الإيداع يُعدَّل ما دام الملف «قيد الانتظار»، وموعد الاستلام ما دامت الوثيقة «جاهزة»
        $expected = $appointment->isPickup() ? DossierStatus::Ready : DossierStatus::Waiting;

        if ($appointment->status !== AppointmentStatus::Booked
            || $appointment->dossier->status !== $expected) {
            $this->fail('appointment', 'لا يمكن تعديل هذا الموعد في حالته الحالية.');
        }

        // RG07: الإلغاء والتأجيل متاحان ما دام الموعد لم يبدأ (الإلغاء المتأخر يُسجَّل إنذارًا)
        if ($appointment->timeSlot->startsAt()->lte(now())) {
            $this->fail('appointment', 'لا يمكن إلغاء أو تأجيل موعد بدأ أو فات وقته.');
        }

        return $appointment;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
