<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // متى استبدل المواطن هذه الوثيقة بعد إخطاره (يُصفَّر حين يراجع العون الملف)
        Schema::table('dossier_documents', function (Blueprint $table) {
            $table->timestamp('corrected_at')->nullable()->after('original_name');
        });

        // ما طلبه العون سابقًا، يبقى ظاهرًا له بعد أن تُصفَّر ملاحظة المراجعة عند إعادة الإرسال
        Schema::table('dossiers', function (Blueprint $table) {
            $table->text('correction_note')->nullable()->after('review_note');
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->dropColumn('correction_note');
        });
        Schema::table('dossier_documents', function (Blueprint $table) {
            $table->dropColumn('corrected_at');
        });
    }
};
