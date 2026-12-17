<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * موعد ثانٍ لكل ملف: استلام الوثيقة الجاهزة من البلدية.
 * kind = deposit (إيداع الملف، الموعد الأصلي) | pickup (استلام الوثيقة).
 * يبقى لكل ملف موعد واحد من كل نوع (RG05)؛ إعادة حجز استلام فائت أو ملغى تُحدِّث السطر نفسه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('kind', 10)->default('deposit')->after('dossier_id');
        });

        // الفهرس المركّب يبدأ بـ dossier_id فيبقى صالحًا للمفتاح الأجنبي بعد حذف القديم
        Schema::table('appointments', function (Blueprint $table) {
            $table->unique(['dossier_id', 'kind']);
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique(['dossier_id']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->unique('dossier_id');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique(['dossier_id', 'kind']);
            $table->dropColumn('kind');
        });
    }
};
