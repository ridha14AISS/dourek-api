<?php

namespace App\Console\Commands\Concerns;

use App\Support\DemoGuard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * يحوّل الأمر إلى قاعدة العرض فقط، مهما كان ملف .env المحمَّل.
 *
 * الترتيب مقصود: نقرأ إعدادات قاعدة العرض من .env.demo، ونفحص الحارس، ثم نستبدل إعدادات الاتصال،
 * وقبل ذلك لا يُفتح أي اتصال بأي قاعدة. فلو شُغّل الأمر خطأً بلا تحديد بيئة لا يلمس القاعدة الأساسية أبدًا.
 */
trait UsesDemoDatabase
{
    /** @return string اسم قاعدة العرض بعد التحويل */
    protected function switchToDemoDatabase(): string
    {
        $target = DemoGuard::demoConnection();

        DemoGuard::assertSafe($target, [app()->environment(), config('app.env'), env('APP_ENV'), $target['app_env'] ?? '']);

        $connection = config('database.default');

        config([
            "database.connections.{$connection}.driver"   => 'mysql',
            "database.connections.{$connection}.host"     => $target['host'],
            "database.connections.{$connection}.port"     => $target['port'],
            "database.connections.{$connection}.database" => $target['database'],
            "database.connections.{$connection}.username" => $target['username'],
            "database.connections.{$connection}.password" => $target['password'],
            "database.connections.{$connection}.url"      => null,
            "database.connections.{$connection}.options"  => [], // بلا إعدادات التشفير الخاصة بالقاعدة السحابية
            'cache.default'                               => 'array',
        ]);

        DB::purge($connection);

        return $target['database'];
    }

    /** ينشئ قاعدة العرض الفارغة إن لم تكن موجودة (بعد نجاح الحارس فقط) */
    protected function ensureDemoDatabaseExists(string $database): void
    {
        $connection = config('database.default');

        config(['database.connections.demo_admin' => array_merge(config("database.connections.{$connection}"), ['database' => null])]);
        DB::purge('demo_admin');

        DB::connection('demo_admin')->statement("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        DB::purge('demo_admin');
        DB::purge($connection);
    }

    /** تأكيد أخير بعد الاتصال: القاعدة المفتوحة فعلًا هي قاعدة العرض */
    protected function assertConnectedToDemo(): void
    {
        $actual = DB::connection()->getDatabaseName();

        if ($actual !== config('demo.database')) {
            throw new RuntimeException("توقفتُ: القاعدة المفتوحة فعلًا هي «{$actual}» وليست قاعدة العرض.");
        }
    }
}
