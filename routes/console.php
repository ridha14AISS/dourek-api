<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// تعليم الغائبين كل 15 دقيقة (EF17) مع منع التداخل وتسجيل أي تعثر
Schedule::command('appointments:mark-absent')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->onFailure(fn () => Log::critical('appointments:mark-absent failed'));

// إرسال تذكيرات قبل 24 ساعة وقبل ساعتين من الموعد
Schedule::command('appointments:send-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->onFailure(fn () => Log::critical('appointments:send-reminders failed'));

// الوثيقة تصبح «جاهزة» تلقائيًا بعد 15 يومًا من إيداع الملف، ويُشعَر المواطن لحجز موعد الاستلام
Schedule::command('dossiers:auto-ready')
    ->hourly()
    ->withoutOverlapping(30)
    ->onFailure(fn () => Log::critical('dossiers:auto-ready failed'));

// حذف ملفات الغائبين بعد منتصف الليل (كل ساعة: إن كان الخادم نائمًا وقتها يُحذف في أول ساعة يعمل فيها)
Schedule::command('dossiers:purge-absent')
    ->hourly()
    ->withoutOverlapping(30)
    ->onFailure(fn () => Log::critical('dossiers:purge-absent failed'));
