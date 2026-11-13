<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سجل نشاط الأعوان والمدير والنظام (Append-only).
 *
 * لا مفاتيح أجنبية عمدًا: السجل يجب أن يبقى بعد حذف الملف أو الحساب الذي يشير إليه،
 * ولذلك تُحفظ لقطة من الاسم ورقم الوصل في meta. لا يوجد updated_at لأن السطر لا يُعدَّل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable(); // null = النظام الآلي
            $table->string('actor_role', 10);                   // agent | admin | system
            $table->string('action', 40);
            $table->string('subject_type', 30)->nullable();     // dossier | appointment | user | closed_day | time_slot
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('old_status', 20)->nullable();
            $table->string('new_status', 20)->nullable();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['actor_id', 'created_at']);
            $table->index(['action', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
