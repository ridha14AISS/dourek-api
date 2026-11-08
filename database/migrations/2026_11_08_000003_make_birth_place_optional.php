<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // مكان الميلاد لم يعد يُطلب من المواطن؛ يبقى العمود للبيانات القديمة فقط
        Schema::table('dossiers', function (Blueprint $table) {
            $table->string('birth_place')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->string('birth_place')->nullable(false)->change();
        });
    }
};
