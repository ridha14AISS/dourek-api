<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// تعليم الغائبين كل 15 دقيقة (EF17)
Schedule::command('appointments:mark-absent')
    ->everyFifteenMinutes()
    ->withoutOverlapping();