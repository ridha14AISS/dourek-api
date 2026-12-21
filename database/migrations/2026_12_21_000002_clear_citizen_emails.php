<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * أُلغيت ميزة البريد الاختياري للمواطن (ومعها إشعارات البريد): تُمسح العناوين التي حفظها المواطنون.
 * بريد الأعوان والمدير (للدخول) لا يُمسّ. تحديث بيانات فقط، فلا خطر من DDL على TiDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'citizen')->whereNotNull('email')->update(['email' => null]);
    }

    public function down(): void
    {
        // لا رجوع: العناوين الممسوحة لا تُستعاد
    }
};
