<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إنذارات المواطن: إلغاء متأخر لموعد إيداع (أقل من 24 ساعة قبل وقته).
 * سجلّ مستقل لأن إلغاء موعد الإيداع يحذف الملف وموعده، والإنذار يجب أن يبقى ليُحتسب
 * مع الغيابات في عقوبة الحجز (3 خلال 6 أشهر = منع 14 يومًا).
 * محميّ بـ hasTable لأن TiDB لا يتراجع عن DDL إن توقف الترحيل في منتصفه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('booking_warnings')) {
            return;
        }

        Schema::create('booking_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 30)->default('late_cancellation');
            $table->dateTime('appointment_starts_at');
            $table->string('document_type', 30)->nullable();
            $table->string('receipt_number', 30)->nullable();
            $table->timestamp('created_at')->useCurrent();

            // عدّ إنذارات المواطن خلال المدة (عند كل حجز وعند عرض حسابه)
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_warnings');
    }
};
