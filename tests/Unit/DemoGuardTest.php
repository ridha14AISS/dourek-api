<?php

namespace Tests\Unit;

use App\Support\DemoGuard;
use RuntimeException;
use Tests\TestCase;

/** حارس وضع العرض: لا يسمح بالمسح أو الكتابة إلا على dourek_demo المحلية. لا يفتح أي اتصال بقاعدة بيانات. */
class DemoGuardTest extends TestCase
{
    private function safe(): array
    {
        return ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'dourek_demo'];
    }

    public function test_the_demo_database_on_this_machine_is_accepted(): void
    {
        $this->assertSame([], DemoGuard::problems($this->safe(), ['demo', 'local']));
        DemoGuard::assertSafe($this->safe(), 'demo');
        DemoGuard::assertSafe(['host' => 'localhost', 'port' => '3306', 'database' => 'dourek_demo'], 'local');
    }

    public function test_production_is_refused_from_any_source(): void
    {
        foreach (['production', 'PRODUCTION'] as $env) {
            $this->assertNotEmpty(DemoGuard::problems($this->safe(), $env));
        }

        // يكفي أن يكون أحد المصادر production
        $this->assertNotEmpty(DemoGuard::problems($this->safe(), ['demo', 'local', 'production']));
    }

    public function test_any_other_database_name_is_refused(): void
    {
        foreach (['dourek', 'dourek_test', 'dourek_demo2', 'Dourek_Demo', ''] as $name) {
            $problems = DemoGuard::problems(['host' => '127.0.0.1', 'port' => '3306', 'database' => $name], 'demo');
            $this->assertNotEmpty($problems, "قاعدة «{$name}» يجب أن تُرفض");
        }
    }

    public function test_a_remote_host_is_refused_even_with_the_demo_name(): void
    {
        foreach (['gateway01.eu-central-1.prod.aws.tidbcloud.com', '10.0.0.5', '192.168.1.20', ''] as $host) {
            $problems = DemoGuard::problems(['host' => $host, 'port' => '4000', 'database' => 'dourek_demo'], 'demo');
            $this->assertNotEmpty($problems, "الخادم «{$host}» يجب أن يُرفض");
        }
    }

    public function test_the_refusal_message_is_in_plain_arabic_and_names_the_reason(): void
    {
        try {
            DemoGuard::assertSafe(['host' => 'db.example.com', 'port' => '4000', 'database' => 'dourek'], 'production');
            $this->fail('كان يجب أن يُرفض');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('رفضتُ العمل حمايةً لقاعدتك الأساسية', $e->getMessage());
            $this->assertStringContainsString('production', $e->getMessage());
            $this->assertStringContainsString('dourek_demo', $e->getMessage());
            $this->assertStringContainsString('127.0.0.1', $e->getMessage());
        }
    }

    public function test_the_demo_commands_never_run_when_demo_mode_is_off_by_default(): void
    {
        // الإعداد الافتراضي (الإنتاج و.env العادي): وضع العرض مغلق
        $this->assertFalse((bool) config('demo.enabled'));
        $this->assertSame('dourek_demo', config('demo.database'));
    }
}
