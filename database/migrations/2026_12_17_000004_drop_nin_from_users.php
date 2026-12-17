<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * رقم التعريف الوطني لم يعد مستعملًا: المواطن يسجّل ويدخل برقم هاتفه.
 * كل خطوة تتحقق أولًا لأن TiDB لا يتراجع عن DDL عند الفشل، ولا يحذف عمودًا داخل فهرس.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('users', 'users_nin_unique')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropUnique('users_nin_unique'));
        }

        if (Schema::hasColumn('users', 'nin')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('nin'));
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('nin', 18)->nullable()->unique()->after('id');
        });
    }
};
