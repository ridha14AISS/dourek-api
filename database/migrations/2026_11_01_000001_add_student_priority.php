<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // عدد أماكن الفترة المحجوزة للتلاميذ (تتحول إلى عادية قبل الموعد بـ 48 ساعة)
        Schema::table('time_slots', function (Blueprint $table) {
            $table->unsignedSmallInteger('priority_capacity')->default(0)->after('capacity');
        });

        // ملف تلميذ مقبل على شهادة التعليم المتوسط (أولوية بطاقة التعريف لأول مرة)
        Schema::table('dossiers', function (Blueprint $table) {
            $table->boolean('is_student_priority')->default(false)->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropColumn('is_student_priority');
        });

        Schema::table('time_slots', function (Blueprint $table) {
            $table->dropColumn('priority_capacity');
        });
    }
};

