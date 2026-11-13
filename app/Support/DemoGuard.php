<?php

namespace App\Support;

use Dotenv\Dotenv;
use RuntimeException;

/**
 * حارس وضع العرض: يمنع أي كتابة أو مسح إلا على قاعدة العرض المحلية.
 *
 * الشروط كلها واجبة معًا:
 *  1) البيئة ليست production.
 *  2) اسم القاعدة هو dourek_demo بالضبط.
 *  3) الخادم هو هذا الجهاز (127.0.0.1 أو localhost).
 *  4) القاعدة ليست هي القاعدة المكتوبة في ملف .env الأساسي (قاعدة الإنتاج).
 */
final class DemoGuard
{
    /** يعيد إعدادات الاتصال المقروءة من .env.demo، دون أن يلمس .env الأساسي */
    public static function demoConnection(): array
    {
        $file = base_path('.env.demo');

        if (! is_file($file)) {
            throw new RuntimeException('الملف .env.demo غير موجود في مجلد dourek-api. انسخ .env.demo.example إلى .env.demo وراجع DEMO.md.');
        }

        $v = Dotenv::parse((string) file_get_contents($file));

        return [
            'host'     => $v['DB_HOST'] ?? '',
            'port'     => $v['DB_PORT'] ?? '3306',
            'database' => $v['DB_DATABASE'] ?? '',
            'username' => $v['DB_USERNAME'] ?? '',
            'password' => $v['DB_PASSWORD'] ?? '',
            'app_env'  => $v['APP_ENV'] ?? '',
        ];
    }

    /** قاعدة .env الأساسي (الإنتاج) للمقارنة فقط: لا يُفتح بها أي اتصال */
    private static function mainConnection(): array
    {
        $file = base_path('.env');

        if (! is_file($file)) {
            return [];
        }

        $v = Dotenv::parse((string) file_get_contents($file));

        return ['host' => $v['DB_HOST'] ?? '', 'port' => $v['DB_PORT'] ?? '', 'database' => $v['DB_DATABASE'] ?? ''];
    }

    /**
     * @param  array{host:string,port:string,database:string}  $target  القاعدة التي سيعمل عليها الأمر
     * @param  string|string[]  $environments  أسماء البيئة من كل المصادر (خيار --env، APP_ENV، إعدادات الملف). أي production = رفض
     * @return string[] أسباب الرفض (فارغة = آمن)
     */
    public static function problems(array $target, string|array $environments): array
    {
        $problems = [];
        $environments = array_filter((array) $environments);

        if (in_array('production', array_map('strtolower', $environments), true)) {
            $problems[] = 'البيئة production، ووضع العرض لا يعمل فيها.';
        }

        if (($target['database'] ?? '') !== config('demo.database')) {
            $problems[] = 'اسم القاعدة «'.($target['database'] ?? '').'» وليس «'.config('demo.database').'».';
        }

        if (! in_array($target['host'] ?? '', config('demo.allowed_hosts'), true)) {
            $problems[] = 'الخادم «'.($target['host'] ?? '').'» ليس هذا الجهاز. قاعدة العرض تُقبل على 127.0.0.1 فقط.';
        }

        $main = self::mainConnection();

        if ($main && ($main['database'] ?? null) === ($target['database'] ?? null)
            && ($main['host'] ?? null) === ($target['host'] ?? null)
            && (string) ($main['port'] ?? '') === (string) ($target['port'] ?? '')) {
            $problems[] = 'هذه القاعدة هي نفسها القاعدة الأساسية في .env.';
        }

        return $problems;
    }

    /** يرمي استثناءً برسالة عربية بسيطة إن لم تكن القاعدة آمنة */
    public static function assertSafe(array $target, string|array $environments): void
    {
        $problems = self::problems($target, $environments);

        if ($problems) {
            throw new RuntimeException("رفضتُ العمل حمايةً لقاعدتك الأساسية:\n - ".implode("\n - ", $problems));
        }
    }
}
