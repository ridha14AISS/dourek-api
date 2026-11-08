<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // مكان الإقامة (ولاية + بلدية) على الحساب؛ يحلّ محل كتابة العنوان في كل حجز.
        // الأسماء تُخزَّن مع الرموز حتى تبقى ثابتة إن تغيّرت مجموعة البيانات.
        Schema::table('users', function (Blueprint $table) {
            $table->string('wilaya_code', 2)->nullable()->after('birth_locked_at');
            $table->unsignedInteger('commune_id')->nullable()->after('wilaya_code');
            $table->string('wilaya_name', 100)->nullable()->after('commune_id');
            $table->string('commune_name', 100)->nullable()->after('wilaya_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['wilaya_code', 'commune_id', 'wilaya_name', 'commune_name']);
        });
    }
};
