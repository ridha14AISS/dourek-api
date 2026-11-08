<?php

namespace App\Services;

use App\Support\Algeria;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\DossierStatus;
use App\Enums\RequestReason;
use App\Events\AppointmentCancelled;
use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class BookingService
{
    /**
     * إنشاء الملف ورفع الوثائق وحجز الموعد في معاملة واحدة.
     *
     * @param array<string, UploadedFile> $files  المفتاح = قيمة DocumentKind
     */
    public function book(User $citizen, array $data, array $files): Appointment
    {
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($citizen, $data, $files, &$storedPaths) {
                // قفل المواطن (أول عملية في المعاملة): يمنع طلبين متزامنين من تجاوز RG02
                $citizen = User::whereKey($citizen->id)->lockForUpdate()->first();

                // بيانات الميلاد تأتي من الحساب (تُدخل مرة واحدة)
                if (! $citizen->hasBirthData()) {
                    $this->fail('profile', 'أكمل تاريخ ومكان ميلادك في حسابك قبل الحجز.');
                }
                if (! $citizen->hasResidence()) {
                    $this->fail('profile', 'اختر ولايتك وبلديتك في حسابك قبل الحجز.');
                }

                // سياسة الغياب المتكرر: منع الحجز مؤقتًا إذا بلغ الحد الأقصى للغياب غير المعذور
                if ($blockedUntil = $citizen->bookingBlockedUntil()) {
                    $this->fail(
                        'time_slot_id',
                        'تم تعليق الحجز مؤقتًا حتى تاريخ ' . $blockedUntil->format('Y-m-d') . ' بسبب تكرار الغياب عن المواعيد المحجوزة.'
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

                foreach (DocumentRequirements::for($type, $reason, $isStudent) as $kind) {
                    $file = $files[$kind->value] ?? null;

                    if (! $file instanceof UploadedFile) {
                        $this->fail("documents.{$kind->value}", 'الوثيقة مطلوبة: ' . $kind->label());
                    }

                    $path = $file->store("dossiers/{$dossier->id}", 'local');
                    $storedPaths[] = $path;

                    $dossier->documents()->create([
                        'kind'          => $kind,
                        'path'          => $path,
                        'original_name' => $file->getClientOriginalName(),
                    ]);
                }

                $appointment = Appointment::create([
                    'dossier_id'   => $dossier->id,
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
        } catch (Throwable $e) {
            // لا نترك ملفات يتيمة على القرص إذا فشلت المعاملة
            foreach ($storedPaths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /** إلغاء الموعد (RG07: قبل 24 ساعة على الأقل) */
    public function cancel(Appointment $appointment, User $citizen): Appointment
    {
        $cancelled = DB::transaction(function () use ($appointment, $citizen) {
            $appointment = $this->lockModifiable($appointment->id);

            $appointment->update(['status' => AppointmentStatus::Cancelled]);
            $appointment->dossier->changeStatus(DossierStatus::Cancelled, $citizen, 'إلغاء من طرف المواطن');

            return $appointment->refresh()->load(['dossier', 'timeSlot']);
        });

        AppointmentCancelled::dispatch($cancelled);

        return $cancelled;
    }

    /** تأجيل الموعد إلى فترة أخرى (RG07 + RG03 + RG04) */
    public function reschedule(Appointment $appointment, int $newSlotId, User $citizen): Appointment
    {
        return DB::transaction(function () use ($appointment, $newSlotId, $citizen) {
            $appointment = $this->lockModifiable($appointment->id);

            if ($appointment->time_slot_id === $newSlotId) {
                $this->fail('time_slot_id', 'اختر فترة مختلفة عن فترتك الحالية.');
            }

            $newSlot = $this->lockBookableSlot($newSlotId, (bool) $appointment->dossier->is_student_priority);

            $appointment->update(['time_slot_id' => $newSlot->id]);

            $appointment->dossier->logs()->create([
                'from_status' => DossierStatus::Waiting->value,
                'to_status'   => DossierStatus::Waiting->value,
                'changed_by'  => $citizen->id,
                'note'        => 'تأجيل الموعد',
            ]);

            return $appointment->refresh()->load(['dossier', 'timeSlot']);
        });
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
        $rows = Appointment::query()
            ->join('dossiers', 'dossiers.id', '=', 'appointments.dossier_id')
            ->where('appointments.time_slot_id', $slot->id)
            ->whereIn('appointments.status', AppointmentStatus::occupyingValues())
            ->lockForUpdate()
            ->get(['appointments.id', 'dossiers.is_student_priority']);

        $occupied        = $rows->count();
        $studentOccupied = $rows->where('is_student_priority', 1)->count();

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

        if ($appointment->status !== AppointmentStatus::Booked
            || $appointment->dossier->status !== DossierStatus::Waiting) {
            $this->fail('appointment', 'لا يمكن تعديل هذا الموعد في حالته الحالية.');
        }

        // RG07
        if ($appointment->timeSlot->startsAt()->lt(now()->addHours(24))) {
            $this->fail('appointment', 'لا يمكن الإلغاء أو التأجيل قبل أقل من 24 ساعة من الموعد.');
        }

        return $appointment;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
