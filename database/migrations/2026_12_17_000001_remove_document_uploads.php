<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * إلغاء رفع الوثائق: المواطن يطّلع على قائمة الوثائق المطلوبة فقط ويحضرها معه يوم الموعد،
 * والعون يفحصها عند الشباك. تسقط معها مراجعة الوثائق عن بعد وطلبات التصحيح.
 *
 * سطور سجل النشاط القديمة (مراجعة، طلب تصحيح) تبقى كما هي: السجل لا يُعدَّل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('dossier_documents');

        // كل خطوة تتحقق أولًا: TiDB لا يتراجع عن DDL عند الفشل، فيجب أن تُستأنف الهجرة بأمان
        if (Schema::hasColumn('dossiers', 'reviewed_by')) {
            Schema::table('dossiers', fn (Blueprint $table) => $table->dropConstrainedForeignId('reviewed_by'));
        }

        // TiDB يرفض حذف عمود داخل فهرس مركّب: نحذف الفهارس التي تضم review_status أولًا
        foreach (['dossiers_status_review_status_index', 'dossiers_review_status_index'] as $index) {
            if (Schema::hasIndex('dossiers', $index)) {
                Schema::table('dossiers', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        $columns = array_values(array_filter(
            ['review_status', 'review_note', 'correction_note', 'reviewed_at'],
            fn ($column) => Schema::hasColumn('dossiers', $column)
        ));

        if ($columns) {
            Schema::table('dossiers', fn (Blueprint $table) => $table->dropColumn($columns));
        }

        // الملفات المرفوعة سابقًا لم يعد لها مرجع في القاعدة
        Storage::disk('local')->deleteDirectory('dossiers');
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            $table->string('review_status', 20)->default('pending')->after('status')->index();
            $table->text('review_note')->nullable()->after('review_status');
            $table->text('correction_note')->nullable()->after('review_note');
            $table->timestamp('reviewed_at')->nullable()->after('correction_note');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')
                ->constrained('users')->nullOnDelete();
            $table->index(['status', 'review_status']);
        });

        Schema::create('dossier_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dossier_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('path');
            $table->string('original_name');
            $table->timestamp('corrected_at')->nullable();
            $table->timestamps();

            $table->unique(['dossier_id', 'kind']);
        });
    }
};
