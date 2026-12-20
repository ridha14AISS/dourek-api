<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اشتراكات إشعارات الويب (Web Push): جهاز واحد = سطر واحد.
 * مبني على جدول حزمة laravel-notification-channels/webpush بطول endpoint النهائي (1024 بترميز ascii)،
 * ومحميّ بـ hasTable لأن TiDB لا يتراجع عن DDL إن توقف الترحيل في منتصفه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('push_subscriptions')) {
            return;
        }

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            // فهرس (subscribable_type, subscribable_id): البحث عن أجهزة المواطن عند كل إشعار
            $table->morphs('subscribable', 'push_subscriptions_subscribable_morph_idx');
            $table->string('endpoint', 1024)->charset('ascii')->unique();
            $table->string('public_key')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('content_encoding')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
