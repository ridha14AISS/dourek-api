<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Models\ClosedDay;
use App\Models\Dossier;
use App\Models\User;
use App\Observers\AgentAccountObserver;
use App\Observers\AppointmentActivityObserver;
use App\Observers\ClosedDayActivityObserver;
use App\Observers\DossierActivityObserver;
use App\Services\ActivityLogger;
use App\Support\DemoGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // نسخة واحدة في الطلب: تحمل سياق العملية ووضع «النظام الآلي»
        $this->app->singleton(ActivityLogger::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // وضع العرض: لا يقلع الخادم إلا على قاعدة العرض المحلية (حماية ثانية غير أمري demo:*)
        if (config('demo.enabled')) {
            $connection = config('database.connections.'.config('database.default'), []);

            DemoGuard::assertSafe(
                ['host' => (string) ($connection['host'] ?? ''), 'port' => (string) ($connection['port'] ?? ''), 'database' => (string) ($connection['database'] ?? '')],
                [app()->environment(), config('app.env')]
            );
        }

        // سجل النشاط: كل التسجيل يمر من هذه الـ observers (ومن الحدث StaffActionPerformed)
        Dossier::observe(DossierActivityObserver::class);
        Appointment::observe(AppointmentActivityObserver::class);
        User::observe(AgentAccountObserver::class);
        ClosedDay::observe(ClosedDayActivityObserver::class);

        // المزامنة بين الأجهزة: أي حفظ أو حذف يغيّر «بصمة» الأعوان والمدير فتتحدث شاشاتهم المفتوحة
        foreach (\App\Support\SyncStamp::watchedModels() as $model) {
            $model::saved(fn () => \App\Support\SyncStamp::bump());
            $model::deleted(fn () => \App\Support\SyncStamp::bump());
        }

        // المزامنة: كل جهاز مفتوح يسأل كل بضع ثوانٍ (وعند العودة إلى الصفحة)؛ سقف واسع لكل حساب
        RateLimiter::for('sync', fn (Request $request) => Limit::perMinute(120)->by('sync:'.($request->user()?->id ?: $request->ip())));

        // الدخول: عدّاد لكل حساب مع IP، وسقف أوسع للـ IP كله
        RateLimiter::for('login', function (Request $request) {
            // الهاتف نفسه بصيغ مختلفة يشترك في عدّاد واحد
            $login   = strtolower(trim((string) $request->input('login')));
            $account = \App\Support\Phone::normalize($login) ?? $login;

            return [
                Limit::perMinute(8)->by($account.'|'.$request->ip()),
                Limit::perMinute(60)->by($request->ip()),
            ];
        });

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('track', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
    }
}
