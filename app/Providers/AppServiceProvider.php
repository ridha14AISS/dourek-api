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
        // سجل النشاط: كل التسجيل يمر من هذه الـ observers (ومن الحدث StaffActionPerformed)
        Dossier::observe(DossierActivityObserver::class);
        Appointment::observe(AppointmentActivityObserver::class);
        User::observe(AgentAccountObserver::class);
        ClosedDay::observe(ClosedDayActivityObserver::class);

        // الدخول: عدّاد لكل حساب مع IP، وسقف أوسع للـ IP كله
        RateLimiter::for('login', function (Request $request) {
            $account = strtolower(trim((string) $request->input('login')));

            return [
                Limit::perMinute(8)->by($account.'|'.$request->ip()),
                Limit::perMinute(60)->by($request->ip()),
            ];
        });

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('track', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
    }
}
