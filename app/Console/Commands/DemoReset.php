<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesDemoDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DemoReset extends Command
{
    use UsesDemoDatabase;

    protected $signature = 'demo:reset {--yes : تجاوز سؤال التأكيد (يستعمله ملف التشغيل فقط)}';

    protected $description = 'يمسح قاعدة العرض dourek_demo ويملؤها من جديد بتواريخ اليوم (لا يلمس قاعدتك الأساسية)';

    public function handle(): int
    {
        try {
            $database = $this->switchToDemoDatabase();
            $this->ensureDemoDatabaseExists($database);
            $this->assertConnectedToDemo();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warn("سأمسح كل شيء في القاعدة «{$database}» (قاعدة العرض على هذا الجهاز) ثم أملؤها من جديد.");
        $this->line('قاعدتك الأساسية ليست معنية ولن أفتحها.');

        if (! $this->option('yes') && ! $this->confirm("هل تؤكد مسح القاعدة «{$database}»؟", false)) {
            $this->line('لم يُمسح شيء.');

            return self::SUCCESS;
        }

        // نفرّغ كل الجداول (ومنها سجل النشاط الذي لا يُحذف من التطبيق) في قاعدة العرض وحدها
        Schema::dropAllTables();
        Storage::disk('local')->deleteDirectory('demo'); // وثائق العرض فقط
        $this->info('تم مسح قاعدة العرض.');

        return Artisan::call('demo:fill', [], $this->output) ?: self::SUCCESS;
    }
}
