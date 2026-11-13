<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * حماية سجل النشاط على مستوى قاعدة البيانات: triggers ترفض UPDATE و DELETE.
 *
 * ليست في migration عمدًا: قاعدة الإنتاج (TiDB) لا تدعم الـ triggers، وفشلها كان سيوقف النشر.
 * على TiDB الحماية تكون بالصلاحيات (انظر docs/activity-log.md).
 */
class ProtectActivityLog extends Command
{
    protected $signature = 'activity:protect {--remove : إزالة الحماية (للصيانة فقط)}';

    protected $description = 'يركّب triggers تمنع تعديل أو حذف سجل النشاط (MySQL/MariaDB)';

    public function handle(): int
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->warn("المحرك {$driver} غير مدعوم بهذا الأمر.");

            return self::FAILURE;
        }

        $version = (string) (DB::selectOne('select version() as v')->v ?? '');

        if (stripos($version, 'tidb') !== false) {
            $this->warn('هذه قاعدة TiDB وهي لا تدعم الـ triggers.');
            $this->line('استعمل الصلاحيات بدلها، بمستخدم التطبيق:');
            $this->line('  REVOKE UPDATE, DELETE ON <database>.activity_logs FROM \'<app_user>\'@\'%\';');
            $this->line('التفاصيل في docs/activity-log.md');

            return self::FAILURE;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_delete');

        if ($this->option('remove')) {
            $this->info('أُزيلت حماية سجل النشاط.');

            return self::SUCCESS;
        }

        try {
            DB::unprepared("CREATE TRIGGER activity_logs_no_update BEFORE UPDATE ON activity_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only'");
            DB::unprepared("CREATE TRIGGER activity_logs_no_delete BEFORE DELETE ON activity_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only'");
        } catch (Throwable $e) {
            $this->error('تعذّر تركيب الحماية: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('سجل النشاط محمي الآن: قاعدة البيانات ترفض UPDATE و DELETE عليه.');

        return self::SUCCESS;
    }
}
