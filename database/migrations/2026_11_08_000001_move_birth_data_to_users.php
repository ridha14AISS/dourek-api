<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // تاريخ الميلاد ومكانه صفتان ثابتتان للمواطن: تُدخل مرة واحدة على الحساب
        // وتُنسخ إلى كل ملف وقت الحجز (الملف سجل بما صُرّح به حينها).
        Schema::table('users', function (Blueprint $table) {
            $table->date('birth_date')->nullable()->after('last_name');
            $table->string('birth_place', 100)->nullable()->after('birth_date');
            // بعد أول حجز تُقفل البيانات ولا يغيّرها إلا العون
            $table->timestamp('birth_locked_at')->nullable()->after('birth_place');
        });

        // استرجاع البيانات للحسابات الموجودة من آخر ملف لكل مواطن، مع قفلها لأن لديهم حجزًا فعلًا
        DB::statement(<<<'SQL'
            UPDATE users u
            JOIN (
                SELECT d.citizen_id, d.birth_date, d.birth_place, d.created_at
                FROM dossiers d
                JOIN (SELECT citizen_id, MAX(id) AS latest_id FROM dossiers GROUP BY citizen_id) m
                  ON m.latest_id = d.id
            ) x ON x.citizen_id = u.id
            SET u.birth_date = x.birth_date,
                u.birth_place = x.birth_place,
                u.birth_locked_at = x.created_at
            WHERE u.birth_date IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['birth_date', 'birth_place', 'birth_locked_at']);
        });
    }
};
