<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** إحصائيات الغياب تبحث في booking_warnings بالسبب وتاريخ الموعد (الملف نفسه يُحذف بعد يوم الغياب) */
return new class extends Migration
{
    private const INDEX = 'booking_warnings_reason_appointment_starts_at_index';

    public function up(): void
    {
        if (! Schema::hasIndex('booking_warnings', self::INDEX)) {
            Schema::table('booking_warnings', fn (Blueprint $table) => $table->index(['reason', 'appointment_starts_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('booking_warnings', self::INDEX)) {
            Schema::table('booking_warnings', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
