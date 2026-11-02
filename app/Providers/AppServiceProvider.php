<?php

namespace App\Providers;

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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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
