<?php

namespace App\Services;

use App\Enums\ActivityAction;
use App\Enums\DossierStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\ActivityPeriod;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * قراءة سجل النشاط: الملخص والسجل المفصّل والتنبيهات.
 * الصفحة والتصدير يمران من هنا معًا، فتتطابق أرقامهما لنفس الفترة.
 */
class ActivityReport
{
    /** أعمدة الملخص: المفتاح => العملية */
    public const SUMMARY_COLUMNS = [
        'approved'    => ActivityAction::ReviewApproved,
        'corrections' => ActivityAction::CorrectionRequested,
        'rejected'    => ActivityAction::DossierRejected,
        'ready'       => ActivityAction::DossierReady,
        'checked_in'  => ActivityAction::CheckedIn,
    ];

    /** أسطر الفترة التي فاعلها بشر (عون أو مدير). النظام الآلي خارج الإحصائيات دائمًا. */
    public function staffQuery(ActivityPeriod $period): Builder
    {
        return $this->periodQuery($period)->whereIn('actor_role', [UserRole::Agent->value, UserRole::Admin->value]);
    }

    public function periodQuery(ActivityPeriod $period): Builder
    {
        return ActivityLog::query()
            ->where('created_at', '>=', $period->start)
            ->where('created_at', '<', $period->end);
    }

    /**
     * صف لكل عون (ولو بلا نشاط) ولكل مدير له نشاط في الفترة، مرتبة أبجديًا.
     * التجميع بـ GROUP BY في قاعدة البيانات.
     *
     * @return array<int, array<string, mixed>>
     */
    public function summary(ActivityPeriod $period): array
    {
        $selects  = ['actor_id', 'COUNT(*) as total'];
        $bindings = [];

        foreach (self::SUMMARY_COLUMNS as $key => $action) {
            $selects[]  = "SUM(CASE WHEN action = ? THEN 1 ELSE 0 END) as {$key}";
            $bindings[] = $action->value;
        }

        $counts = $this->staffQuery($period)
            ->whereNotNull('actor_id')
            ->selectRaw(implode(', ', $selects), $bindings)
            ->groupBy('actor_id')
            ->get()
            ->keyBy('actor_id');

        $users = User::query()
            ->where(function ($q) use ($counts) {
                $q->where('role', UserRole::Agent->value)
                    ->orWhereIn('id', $counts->keys()->all());
            })
            ->whereIn('role', [UserRole::Agent->value, UserRole::Admin->value])
            ->get(['id', 'first_name', 'last_name', 'role', 'is_active'])
            ->keyBy('id');

        $rows = [];

        foreach ($users as $user) {
            $rows[] = $this->summaryRow($user->id, $user->full_name, $user->role->value, (bool) $user->is_active, $counts->get($user->id));
        }

        // فاعل حُذف حسابه: يبقى سطره ظاهرًا بالاسم المحفوظ في السجل
        foreach ($counts as $actorId => $count) {
            if (! $users->has($actorId)) {
                $name = $this->staffQuery($period)->where('actor_id', $actorId)->latest('id')->value('meta')['actor_name'] ?? null;
                $rows[] = $this->summaryRow((int) $actorId, $name ?: "حساب محذوف #{$actorId}", 'agent', false, $count);
            }
        }

        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $rows;
    }

    private function summaryRow(int $id, string $name, string $role, bool $active, ?object $count): array
    {
        $n = fn (string $key) => (int) ($count->{$key} ?? 0);

        $reviewed  = $n('approved') + $n('corrections');
        $decisions = $n('rejected') + $n('ready');

        return [
            'actor_id'        => $id,
            'name'            => $name,
            'role'            => $role,
            'is_active'       => $active,
            'reviewed'        => $reviewed,
            'approved'        => $n('approved'),
            'corrections'     => $n('corrections'),
            'rejected'        => $n('rejected'),
            'ready'           => $n('ready'),
            'checked_in'      => $n('checked_in'),
            'total'           => $n('total'),
            // مؤشرا جودة: null حين لا يوجد مقام
            'correction_rate' => $reviewed > 0 ? round($n('corrections') / $reviewed, 4) : null,
            'rejection_rate'  => $decisions > 0 ? round($n('rejected') / $decisions, 4) : null,
        ];
    }

    /**
     * السجل المفصّل حسب المرشحات.
     *
     * @param  array{actor_id?:?int,actor_role?:?string,action?:?string}  $filters
     */
    public function logs(ActivityPeriod $period, array $filters = []): Builder
    {
        return $this->periodQuery($period)
            ->when($filters['actor_id'] ?? null, fn ($q, $id) => $q->where('actor_id', $id))
            ->when($filters['actor_role'] ?? null, fn ($q, $role) => $q->where('actor_role', $role))
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** شكل السطر في الواجهة والتصدير. رقم التعريف لا يظهر إلا بآخر 4 أرقام. */
    public function present(ActivityLog $log): array
    {
        $meta = $log->meta ?? [];

        return [
            'id'          => $log->id,
            'at'          => $log->created_at->toIso8601String(),
            'actor'       => [
                'id'   => $log->actor_id,
                'role' => $log->actor_role,
                'name' => $log->actor_role === 'system' ? 'النظام الآلي' : ($meta['actor_name'] ?? null),
            ],
            'action'      => ['value' => $log->action->value, 'label' => $log->action->label()],
            'subject'     => [
                'type'      => $log->subject_type,
                'id'        => $log->subject_id,
                'reference' => $meta['receipt_number'] ?? $meta['subject_name'] ?? $meta['date'] ?? null,
                'phone_last4' => $meta['phone_last4'] ?? null,
            ],
            'old_status'  => $this->statusLabel($log->old_status),
            'new_status'  => $this->statusLabel($log->new_status),
            'note'        => $log->note,
            'details'     => collect($meta)->except(['actor_name', 'receipt_number', 'phone_last4', 'nin_last4', 'subject_name'])->all(),
        ];
    }

    private function statusLabel(?string $status): ?string
    {
        return $status ? (DossierStatus::tryFrom($status)?->label() ?? $status) : null;
    }

    /**
     * تنبيهات «يستحق المراجعة». عبارات محايدة، والعتبات من config/activity.php.
     *
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<int, array<string, mixed>>
     */
    public function alerts(ActivityPeriod $period, array $summary): array
    {
        $cfg    = config('activity.alerts');
        $alerts = [];

        // 1) نسبة رفض نهائي مرتفعة، بشرط حد أدنى من القرارات
        foreach ($summary as $row) {
            $decisions = $row['rejected'] + $row['ready'];

            if ($decisions >= (int) $cfg['min_decisions']
                && $row['rejection_rate'] !== null
                && $row['rejection_rate'] > (float) $cfg['rejection_rate']) {
                $alerts[] = [
                    'type'      => 'rejection_rate',
                    'actor_id'  => $row['actor_id'],
                    'name'      => $row['name'],
                    'rate'      => $row['rejection_rate'],
                    'rejected'  => $row['rejected'],
                    'decisions' => $decisions,
                ];
            }
        }

        // 2) ملف تغيّرت حالته أكثر من الحد خلال الفترة (كل الفاعلين، ومنهم النظام)
        $changed = $this->periodQuery($period)
            ->where('subject_type', 'dossier')
            ->whereNotNull('new_status')
            ->whereColumn('old_status', '!=', 'new_status')
            ->selectRaw('subject_id, COUNT(*) as changes')
            ->groupBy('subject_id')
            ->havingRaw('COUNT(*) > ?', [(int) $cfg['max_status_changes']])
            ->orderByDesc('changes')
            ->limit(20)
            ->get();

        foreach ($changed as $item) {
            $receipt = $this->periodQuery($period)
                ->where('subject_type', 'dossier')
                ->where('subject_id', $item->subject_id)
                ->latest('id')
                ->value('meta')['receipt_number'] ?? null;

            $alerts[] = [
                'type'       => 'status_changes',
                'dossier_id' => (int) $item->subject_id,
                'receipt'    => $receipt,
                'changes'    => (int) $item->changes,
            ];
        }

        // 3) عمليات خارج ساعات العمل (عمودان فقط، بالتدفق دون تحميل السجل كله)
        $outside = [];

        $this->staffQuery($period)
            ->whereNotNull('actor_id')
            ->select(['id', 'actor_id', 'created_at'])
            ->reorder('id')
            ->lazyById(1000)
            ->each(function (ActivityLog $log) use (&$outside) {
                if (! self::withinWorkingHours($log->created_at)) {
                    $outside[$log->actor_id] = ($outside[$log->actor_id] ?? 0) + 1;
                }
            });

        $names = collect($summary)->pluck('name', 'actor_id');

        foreach ($outside as $actorId => $count) {
            $alerts[] = [
                'type'     => 'outside_hours',
                'actor_id' => (int) $actorId,
                'name'     => $names[$actorId] ?? "#{$actorId}",
                'count'    => $count,
            ];
        }

        return $alerts;
    }

    public static function withinWorkingHours(Carbon $at): bool
    {
        $cfg = config('activity.working_hours');

        if (! in_array($at->dayOfWeek, (array) $cfg['days'], true)) {
            return false;
        }

        $time = $at->format('H:i');

        return $time >= $cfg['start'] && $time < $cfg['end'];
    }
}
