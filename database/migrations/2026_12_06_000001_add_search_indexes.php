<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * فهارس لأعمدة يُفلتَر بها ولم يكن لها فهرس صالح:
 * - dossiers (status, review_status): طابور مراجعة العون.
 * - dossiers (status, updated_at): تنظيف الملفات المنتهية القديمة.
 * - activity_logs (created_at): تقارير النشاط المفلترة بالفترة وحدها.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->index(['status', 'review_status']);
            $table->index(['status', 'updated_at']);
        });

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropIndex(['status', 'updated_at']);
            $table->dropIndex(['status', 'review_status']);
        });
    }
};
