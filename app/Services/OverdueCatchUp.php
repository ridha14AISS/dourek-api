<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * يعالج ما فات المجدول قبل عرض القوائم: الخادم قد يكون نائمًا وقت نهاية الموعد فلا يُسجَّل الغياب،
 * أو وقت اكتمال مدة الوثيقة فلا تصير جاهزة. يشغّل أوامر المجدول نفسها (تقفل وتعيد الفحص،
 * فلا يتكرر الأثر إن عملت معًا)، مرة في الدقيقة على الأكثر لكل الخادم.
 */
class OverdueCatchUp
{
    private const COMMANDS = ['appointments:mark-absent', 'dossiers:auto-ready', 'dossiers:purge-absent'];

    private const EVERY_SECONDS = 60;

    public function run(): void
    {
        try {
            if (! Cache::add('overdue-catch-up', true, self::EVERY_SECONDS)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);

            return;
        }

        foreach (self::COMMANDS as $command) {
            try {
                Artisan::call($command);
            } catch (Throwable $e) {
                report($e); // تعثّر المعالجة لا يمنع عرض القائمة
            }
        }
    }
}
