<?php

namespace Database\Seeders;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * بيانات تجريبية لصفحة «سجل النشاط»: ثلاثة أعوان وعملياتهم خلال آخر 35 يومًا.
 *
 *   php artisan db:seed --class=ActivityDemoSeeder
 *
 * للتجربة المحلية فقط. السجل لا يُحذف من التطبيق، فلا تشغّله على قاعدة حقيقية.
 * هذا الملف هو المكان الوحيد خارج ActivityLogger الذي يكتب أسطرًا، لأنه يحتاج تواريخ ماضية.
 */
class ActivityDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('ActivityDemoSeeder للتجربة المحلية فقط.');
        }

        mt_srand(20261113); // النتيجة نفسها في كل تشغيل

        $admin = User::where('role', UserRole::Admin->value)->first();

        // [الاسم، اللقب، البريد، ميل للرفض، يعمل أحيانًا خارج الدوام]
        $profiles = [
            ['كريم', 'بوزيد', 'karim.demo@dourek.test', 0.08, false],
            ['أمينة', 'حداد', 'amina.demo@dourek.test', 0.45, false],
            ['يوسف', 'مرابط', 'youcef.demo@dourek.test', 0.12, true],
        ];

        $receipt = 900000;

        foreach ($profiles as [$first, $last, $email, $rejectBias, $late]) {
            $agent = User::firstOrNew(['email' => $email]);
            if (! $agent->exists) {
                $agent->fill(['first_name' => $first, 'last_name' => $last, 'password' => 'Agent@12345']);
                $agent->role = UserRole::Agent;
                $agent->save();
            }

            for ($daysAgo = 35; $daysAgo >= 0; $daysAgo--) {
                $day = today()->subDays($daysAgo);

                if ($day->isFriday() || $day->isSaturday()) {
                    continue;
                }

                foreach (range(1, mt_rand(4, 9)) as $n) {
                    $receipt++;
                    $ref  = ['receipt_number' => 'DRK-DEMO-'.$receipt, 'phone_last4' => str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT)];
                    $hour = $late && mt_rand(1, 12) === 1 ? mt_rand(19, 21) : mt_rand(8, 15);
                    $at   = $day->copy()->setTime($hour, mt_rand(0, 59));

                    // حضور ثم معالجة ثم قرار
                    if (mt_rand(1, 100) <= 75) {
                        $this->row($agent, ActivityAction::CheckedIn, $at->copy()->addMinutes(20), $receipt, $ref + ['method' => mt_rand(1, 6) === 1 ? 'manual' : 'scan'], 'waiting', 'received');
                        $this->row($agent, ActivityAction::ProcessingStarted, $at->copy()->addMinutes(25), $receipt, $ref, 'received', 'processing');

                        if (mt_rand(1, 1000) / 1000 <= $rejectBias) {
                            $this->row($agent, ActivityAction::DossierRejected, $at->copy()->addMinutes(40), $receipt, $ref, 'processing', 'rejected', 'الصورة لا تطابق المواصفات المطلوبة.');
                        } else {
                            $this->row($agent, ActivityAction::DossierReady, $at->copy()->addMinutes(40), $receipt, $ref, 'processing', 'ready');

                            // تسليم الوثيقة في موعد الاستلام بعد أيام
                            $deliveredAt = $at->copy()->addDays(mt_rand(2, 5))->setTime(mt_rand(8, 14), mt_rand(0, 59));
                            if (mt_rand(1, 100) <= 70 && $deliveredAt->lt(now())) {
                                $this->row($agent, ActivityAction::DocumentDelivered, $deliveredAt, $receipt, $ref, 'ready', 'delivered');
                            }
                        }
                    }
                }
            }
        }

        // ملف تغيّرت حالته أكثر من 3 مرات هذا الأسبوع (يظهر في التنبيهات)
        $agent = User::where('email', 'karim.demo@dourek.test')->first();
        $ref   = ['receipt_number' => 'DRK-DEMO-000001', 'phone_last4' => '7788'];
        $at    = now()->subHours(3);
        foreach ([['waiting', 'absent', ActivityAction::MarkedAbsent], ['absent', 'received', ActivityAction::AbsenceReverted], ['received', 'processing', ActivityAction::ProcessingStarted], ['processing', 'ready', ActivityAction::DossierReady]] as $i => [$old, $new, $action]) {
            $this->row($action === ActivityAction::MarkedAbsent ? null : $agent, $action, $at->copy()->addMinutes($i * 10), 1, $ref, $old, $new);
        }

        // أعمال المدير والنظام
        if ($admin) {
            $this->row($admin, ActivityAction::DayClosed, now()->subDays(2)->setTime(9, 5), null, ['date' => today()->addDays(5)->toDateString(), 'cancelled_appointments' => 3], null, null, 'عطلة رسمية', 'closed_day');
            $this->row($admin, ActivityAction::AgentPasswordReset, now()->subDay()->setTime(10, 30), $agent->id, ['subject_name' => $agent->full_name], null, null, null, 'user');
            $this->row($admin, ActivityAction::DocumentDelivered, now()->subDay()->setTime(11, 0), 2, ['receipt_number' => 'DRK-DEMO-000002', 'phone_last4' => '1020'], 'ready', 'delivered');
        }

        foreach (range(1, 6) as $i) {
            $this->row(null, ActivityAction::ReminderSent, now()->subHours($i * 5), 100 + $i, ['receipt_number' => 'DRK-DEMO-0001'.$i, 'window' => $i % 2 ? '24h' : '2h']);
        }
    }

    private function row(?User $actor, ActivityAction $action, $at, ?int $subjectId, array $meta = [], ?string $old = null, ?string $new = null, ?string $note = null, string $subjectType = 'dossier'): void
    {
        if ($at->isFuture()) {
            return;
        }

        ActivityLog::create([
            'actor_id'     => $actor?->id,
            'actor_role'   => $actor ? $actor->role->value : 'system',
            'action'       => $action,
            'subject_type' => $subjectType,
            'subject_id'   => $subjectId,
            'old_status'   => $old,
            'new_status'   => $new,
            'note'         => $note,
            'meta'         => array_filter(['actor_name' => $actor?->full_name] + $meta, fn ($v) => $v !== null),
            'ip_address'   => $actor ? '127.0.0.1' : null,
            'created_at'   => $at,
        ]);
    }
}
