<?php

namespace App\Services;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\ActivityPeriod;
use App\Support\Xlsx;
use Illuminate\Support\Carbon;

/**
 * ملفات Excel لسجل النشاط. الأرقام تأتي من ActivityReport نفسه، فتطابق الصفحة تمامًا.
 *
 * الأرقام تُكتب أرقامًا حقيقية (لا نصوصًا)، والنسب بنسق نسبة مئوية، والتاريخ والساعة بنسقي Excel،
 * فيمكن الفرز والفلترة والجمع مباشرة.
 */
class ActivityExport
{
    public function __construct(private ActivityReport $report) {}

    /** ورقة «الملخص»: صف لكل عون مع سطر مجاميع في الأسفل. @return array{0:string,1:int} [محتوى الملف، عدد الصفوف] */
    public function summary(ActivityPeriod $period, User $exportedBy): array
    {
        $rows = $this->report->summary($period);

        $x = new Xlsx('الملخص');
        $x->columns([26, 10, 13, 11, 14, 14, 15, 12, 17, 13]);

        $x->row([['سجل نشاط الأعوان: الملخص', 'title']], 'title', height: 26);
        $x->row([[$this->rangeText($period), 'subtitle']], 'subtitle');
        $x->row([[$this->exportedText($exportedBy), 'subtitle']], 'subtitle');
        $x->blankRow();

        $header = $x->row(['العون', 'الصفة', 'ملفات راجعها', 'قبلها', 'طلب تصحيحها', 'رفضها نهائيًا', 'جاهزة للاستلام', 'استقبلهم', 'نسبة طلبات التصحيح', 'نسبة الرفض'], 'header', height: 34);

        $sum = ['reviewed' => 0, 'approved' => 0, 'corrections' => 0, 'rejected' => 0, 'ready' => 0, 'checked_in' => 0];

        foreach ($rows as $i => $row) {
            $z = $i % 2 === 1;

            $x->row([
                [$row['name'], 'text'],
                [$row['role'] === 'admin' ? 'مدير' : 'عون', 'center'],
                [$row['reviewed'], 'int'],
                [$row['approved'], 'int'],
                [$row['corrections'], 'int'],
                [$row['rejected'], 'int'],
                [$row['ready'], 'int'],
                [$row['checked_in'], 'int'],
                [$row['correction_rate'], 'pct'],
                [$row['rejection_rate'], 'pct'],
            ], 'text', $z);

            foreach ($sum as $k => $_) {
                $sum[$k] += $row[$k];
            }
        }

        if ($rows) {
            $decisions = $sum['rejected'] + $sum['ready'];

            $x->row([
                ['المجموع', 'total_label'], ['', 'total_label'],
                [$sum['reviewed'], 'total_int'], [$sum['approved'], 'total_int'], [$sum['corrections'], 'total_int'],
                [$sum['rejected'], 'total_int'], [$sum['ready'], 'total_int'], [$sum['checked_in'], 'total_int'],
                [$sum['reviewed'] > 0 ? $sum['corrections'] / $sum['reviewed'] : null, 'total_pct'],
                [$decisions > 0 ? $sum['rejected'] / $decisions : null, 'total_pct'],
            ], 'total_label', height: 22);
        }

        $x->blankRow();
        $x->row([['«راجعها» = قبلها + طلب تصحيحها. نسبة الرفض = المرفوض ÷ (المرفوض + الجاهز للاستلام). العمليات الآلية (الغياب والتذكيرات) لا تُحسب لأي عون.', 'subtitle']], 'subtitle');

        $x->freezeThrough($header)->autoFilter($header, 1, 10, $header + count($rows));

        return [$x->build(), count($rows)];
    }

    /**
     * ورقة «السجل المفصّل» بالمرشحات نفسها المستعملة في الصفحة.
     *
     * @param  array{actor_id?:int,actor_role?:string,action?:string}  $filters
     * @return array{0:string,1:int}
     */
    public function logs(ActivityPeriod $period, array $filters, User $exportedBy): array
    {
        $x = new Xlsx('السجل المفصّل');
        $x->columns([12, 8, 22, 9, 24, 19, 13, 15, 15, 42, 34]);

        $x->row([['سجل نشاط الأعوان: السجل المفصّل', 'title']], 'title', height: 26);
        $x->row([[$this->rangeText($period), 'subtitle']], 'subtitle');

        $filterText = $this->filtersText($filters);
        if ($filterText !== '') {
            $x->row([[$filterText, 'subtitle']], 'subtitle');
        }
        $x->row([[$this->exportedText($exportedBy), 'subtitle']], 'subtitle');
        $x->blankRow();

        $header = $x->row(['التاريخ', 'الساعة', 'الفاعل', 'الصفة', 'العملية', 'المرجع', 'آخر 4 من رقم التعريف', 'الحالة السابقة', 'الحالة الجديدة', 'الملاحظة أو السبب', 'تفاصيل'], 'header', height: 34);

        $count = 0;

        // بالتدفق: لا يُحمَّل السجل كله في الذاكرة
        $this->report->logs($period, $filters)->lazy(500)->each(function (ActivityLog $log) use ($x, &$count) {
            $row = $this->report->present($log);

            $x->row([
                [$log->created_at, 'date'],
                [$log->created_at, 'time'],
                [$row['actor']['name'], 'text'],
                [self::roleLabel($row['actor']['role']), 'center'],
                [$row['action']['label'], 'text'],
                [$row['subject']['reference'], 'center'],
                [$row['subject']['nin_last4'] ? '••••'.$row['subject']['nin_last4'] : null, 'center'],
                [$row['old_status'], 'center'],
                [$row['new_status'], 'center'],
                [$row['note'], 'text'],
                [self::detailsText($row['details']), 'text'],
            ], 'text', $count % 2 === 1);

            $count++;
        });

        if ($count === 0) {
            $x->row([['لا توجد عمليات في هذه الفترة.', 'subtitle']], 'subtitle');
        }

        $x->freezeThrough($header)->autoFilter($header, 1, 11, $header + $count);

        return [$x->build(), $count];
    }

    /* ---------------------------------------------------------------- */

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            'admin'  => 'مدير',
            'system' => 'النظام',
            default  => 'عون',
        };
    }

    private function rangeText(ActivityPeriod $period): string
    {
        $from = $period->start->toDateString();
        $to   = $period->lastDay()->toDateString();

        return $from === $to ? "الفترة: {$from}" : "الفترة: من {$from} إلى {$to}";
    }

    private function exportedText(User $user): string
    {
        return 'صُدِّر بواسطة '.$user->full_name.' في '.Carbon::now()->format('Y-m-d H:i');
    }

    /** وصف المرشحات المطبَّقة، ليعرف قارئ الملف ما الذي يراه */
    private function filtersText(array $filters): string
    {
        $parts = [];

        if (! empty($filters['actor_id'])) {
            $user = User::find($filters['actor_id']);
            $name = $user?->full_name
                ?? ActivityLog::where('actor_id', $filters['actor_id'])->latest('id')->value('meta')['actor_name']
                ?? "#{$filters['actor_id']}";
            $parts[] = "العون: {$name}";
        }

        if (! empty($filters['actor_role'])) {
            $parts[] = 'الصفة: '.self::roleLabel($filters['actor_role']);
        }

        if (! empty($filters['action'])) {
            $parts[] = 'العملية: '.(ActivityAction::tryFrom($filters['action'])?->label() ?? $filters['action']);
        }

        return $parts ? 'المرشحات: '.implode(' · ', $parts) : '';
    }

    /** تفاصيل إضافية بنص مقروء (مطابقة لما تعرضه الصفحة) */
    public static function detailsText(array $d): string
    {
        $parts = [];

        if (($d['method'] ?? null) === 'manual') $parts[] = 'تسجيل يدوي دون مسح';
        if (($d['mode'] ?? null) === 'excuse') $parts[] = 'عذر مقبول';
        if (($d['mode'] ?? null) === 'attended') $parts[] = 'حضر فعلًا';
        if (isset($d['window'])) $parts[] = $d['window'] === '24h' ? 'قبل 24 ساعة' : 'قبل ساعتين';
        if (! empty($d['cancelled_appointments'])) $parts[] = "المواعيد الملغاة: {$d['cancelled_appointments']}";
        if (isset($d['old_birth_date'], $d['new_birth_date'])) $parts[] = "تاريخ الميلاد: {$d['old_birth_date']} ← {$d['new_birth_date']}";
        if (isset($d['created'])) $parts[] = "الفترات الجديدة: {$d['created']}";
        if (isset($d['old_capacity'], $d['new_capacity'])) $parts[] = "الأماكن: {$d['old_capacity']} ← {$d['new_capacity']}";
        if (isset($d['documents'])) $parts[] = "الوثائق المحذوفة: {$d['documents']}";
        if (isset($d['scope'])) $parts[] = $d['scope'] === 'logs' ? 'السجل المفصّل' : 'جدول الملخص';
        if (isset($d['date'])) $parts[] = "اليوم: {$d['date']}".(isset($d['time']) ? " {$d['time']}" : '');

        return implode(' · ', $parts);
    }
}
