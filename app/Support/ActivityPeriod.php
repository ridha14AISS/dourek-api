<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * مرشّح الفترة في سجل النشاط: اليوم، هذا الأسبوع، هذا الشهر، أو فترة مخصصة.
 *
 * الحدود بتوقيت التطبيق (Africa/Algiers) وهو نفسه توقيت الطوابع المخزّنة.
 * الفترة نصف مفتوحة [start, end) حتى لا يُحسب سطر منتصف الليل في يومين.
 */
final class ActivityPeriod
{
    public const PERIODS = ['today', 'week', 'month', 'custom'];

    public function __construct(
        public readonly string $period,
        public readonly Carbon $start,
        public readonly Carbon $end, // حصري
    ) {}

    public static function rules(): array
    {
        return [
            'period' => ['nullable', 'in:'.implode(',', self::PERIODS)],
            'from'   => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to'     => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public static function fromRequest(Request $request): self
    {
        $data = $request->validate(self::rules(), [
            'from.required_if'  => 'حدّد بداية الفترة.',
            'to.required_if'    => 'حدّد نهاية الفترة.',
            'to.after_or_equal' => 'نهاية الفترة يجب أن تكون بعد بدايتها.',
        ]);

        return self::resolve($data['period'] ?? 'today', $data['from'] ?? null, $data['to'] ?? null);
    }

    public static function resolve(string $period, ?string $from = null, ?string $to = null): self
    {
        $now = now();

        switch ($period) {
            case 'week':
                $start = $now->copy()->startOfWeek((int) config('activity.week_starts_on', 0));
                $end   = $start->copy()->addWeek();
                break;

            case 'month':
                $start = $now->copy()->startOfMonth();
                $end   = $start->copy()->addMonth();
                break;

            case 'custom':
                $start = Carbon::createFromFormat('Y-m-d', (string) $from)->startOfDay();
                $end   = Carbon::createFromFormat('Y-m-d', (string) $to)->startOfDay()->addDay();

                if ($start->diffInDays($end) > (int) config('activity.max_range_days', 366)) {
                    throw ValidationException::withMessages(['to' => ['أقصى مدى للفترة سنة واحدة.']]);
                }
                break;

            default:
                $period = 'today';
                $start  = $now->copy()->startOfDay();
                $end    = $start->copy()->addDay();
        }

        return new self($period, $start, $end);
    }

    /** آخر يوم مشمول (للعرض) */
    public function lastDay(): Carbon
    {
        return $this->end->copy()->subDay();
    }

    public function toArray(): array
    {
        return [
            'period' => $this->period,
            'from'   => $this->start->toDateString(),
            'to'     => $this->lastDay()->toDateString(),
        ];
    }
}
