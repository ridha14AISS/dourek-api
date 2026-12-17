<?php

namespace App\Services;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\Dossier;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * الخدمة الوحيدة التي تكتب في سجل النشاط.
 *
 * تُستدعى من أماكن مركزية فقط: الـ Observers (تغيّر الملف والموعد والحساب واليوم المغلق)
 * ومستمع الحدث StaffActionPerformed (العمليات الجماعية والتصدير). المتحكمات لا تكتب فيها مباشرة.
 *
 * الفاعل يُستنتج من الجلسة: عون أو مدير. أعمال المواطن والزائر لا تُسجَّل هنا
 * (لها سجل الحالات الخاص بالملف). الأوامر المجدولة تعمل داخل asSystem() فيُسجَّل الفاعل «system».
 */
class ActivityLogger
{
    private int $systemDepth = 0;

    /** @var array<string, array<string, mixed>> تفاصيل يضيفها المتحكم للعملية التالية من نوع معيّن */
    private array $context = [];

    /** تنفيذ كتلة باسم النظام الآلي (الأوامر المجدولة) */
    public function asSystem(callable $callback): mixed
    {
        $this->systemDepth++;

        try {
            return $callback();
        } finally {
            $this->systemDepth--;
        }
    }

    /**
     * تفاصيل لا يعرفها الـ Observer (سبب إلغاء الغياب، طريقة تسجيل الحضور…).
     * تُستهلك مع أول سطر يُكتب لهذه العملية. المفتاح note يذهب إلى عمود الملاحظة والباقي إلى meta.
     */
    public function withContext(ActivityAction $action, array $context): void
    {
        $this->context[$action->value] = array_merge($this->context[$action->value] ?? [], $context);
    }

    /**
     * @param  array{old_status?:?string,new_status?:?string,note?:?string,meta?:array<string,mixed>}  $details
     */
    public function log(ActivityAction $action, ?Model $subject = null, array $details = []): ?ActivityLog
    {
        $actor = $this->resolveActor();

        $context = $this->context[$action->value] ?? [];
        unset($this->context[$action->value]);

        if ($actor === null) {
            return null; // مواطن أو زائر: خارج نطاق هذا السجل
        }

        $note = $details['note'] ?? ($context['note'] ?? null);
        unset($context['note']);

        $meta = array_filter(
            array_merge(
                ['actor_name' => $actor['name']],
                $this->snapshot($subject),
                $context,
                $details['meta'] ?? [],
            ),
            fn ($value) => $value !== null && $value !== ''
        );

        return ActivityLog::create([
            'actor_id'     => $actor['id'],
            'actor_role'   => $actor['role'],
            'action'       => $action,
            'subject_type' => $subject ? self::subjectType($subject) : null,
            'subject_id'   => $subject?->getKey(),
            'old_status'   => $details['old_status'] ?? null,
            'new_status'   => $details['new_status'] ?? null,
            'note'         => filled($note) ? mb_substr((string) $note, 0, 2000) : null,
            'meta'         => $meta ?: null,
            'ip_address'   => $actor['role'] === 'system' ? null : request()?->ip(),
            'created_at'   => now(),
        ]);
    }

    public static function subjectType(Model $subject): string
    {
        return match (true) {
            $subject instanceof Dossier     => 'dossier',
            $subject instanceof Appointment => 'appointment',
            $subject instanceof User        => 'user',
            $subject instanceof ClosedDay   => 'closed_day',
            $subject instanceof TimeSlot    => 'time_slot',
            default                         => 'other',
        };
    }

    /** @return array{id:?int,role:string,name:?string}|null */
    private function resolveActor(): ?array
    {
        if ($this->systemDepth > 0) {
            return ['id' => null, 'role' => 'system', 'name' => null];
        }

        $user = auth()->user() ?? request()?->user();

        if (! $user instanceof User || ! in_array($user->role, [UserRole::Agent, UserRole::Admin], true)) {
            return null;
        }

        return ['id' => $user->id, 'role' => $user->role->value, 'name' => $user->full_name];
    }

    /** لقطة تبقى مقروءة حتى لو حُذف الملف أو الحساب لاحقًا. لا يُحفظ رقم الهاتف كاملًا. */
    private function snapshot(?Model $subject): array
    {
        if ($subject instanceof Dossier) {
            $phone = (string) ($subject->citizen?->phone ?? '');

            return [
                'receipt_number' => $subject->receipt_number,
                'phone_last4'    => $phone !== '' ? substr($phone, -4) : null,
            ];
        }

        if ($subject instanceof User) {
            return ['subject_name' => $subject->full_name];
        }

        if ($subject instanceof ClosedDay) {
            return ['date' => $subject->closed_date?->toDateString()];
        }

        if ($subject instanceof TimeSlot) {
            return [
                'date' => $subject->slot_date?->toDateString(),
                'time' => substr((string) $subject->start_time, 0, 5),
            ];
        }

        return [];
    }
}
