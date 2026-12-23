<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesDemoDatabase;
use App\Services\DemoDataBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class DemoFill extends Command
{
    use UsesDemoDatabase;

    protected $signature = 'demo:fill';

    protected $description = 'يملأ قاعدة العرض dourek_demo ببيانات وهمية (لا يلمس قاعدتك الأساسية أبدًا)';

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

        $this->info("قاعدة العرض: {$database} (على هذا الجهاز).");

        if (Schema::hasTable('users') && DB::table('users')->exists()) {
            $this->error('قاعدة العرض ممتلئة بالفعل. لإعادة ملئها بتواريخ جديدة شغّل: php artisan demo:reset');

            return self::FAILURE;
        }

        $this->line('1/2 تجهيز الجداول...');
        Artisan::call('migrate', ['--force' => true]);

        $this->line('2/2 توليد البيانات الوهمية، قد يستغرق دقيقة...');
        $summary = app(DemoDataBuilder::class)->build(fn (string $step) => $this->line('   '.$step));

        Artisan::call('dossiers:purge-absent'); // كما في التطبيق: لا تبقى ملفات غياب من أيام سابقة

        $this->newLine();
        $this->info('تم ملء قاعدة العرض. الأعداد:');
        $this->table(['البند', 'العدد'], collect($summary)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line('حسابات الدخول التجريبية مكتوبة في ملف DEMO.md.');

        return self::SUCCESS;
    }
}
