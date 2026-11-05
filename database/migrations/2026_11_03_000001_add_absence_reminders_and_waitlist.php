<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_slots', function (Blueprint $table) {
            $table->dateTime('starts_at')->nullable()
                ->virtualAs('TIMESTAMP(slot_date, start_time)');
            $table->dateTime('ends_at')->nullable()
                ->virtualAs('TIMESTAMP(slot_date, end_time)');

            $table->index('starts_at');
            $table->index('ends_at');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('excused_at')->nullable()->after('checked_in_by');
            $table->timestamp('reminded_24h_at')->nullable()->after('excused_at');
            $table->timestamp('reminded_2h_at')->nullable()->after('reminded_24h_at');

            $table->index(['status', 'time_slot_id']);
        });

        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('time_slot_id')->constrained('time_slots')->cascadeOnDelete();
            $table->string('status', 20)->default('waiting'); // waiting | offered | expired
            $table->timestamp('offered_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'time_slot_id']);
            $table->index(['time_slot_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['status', 'time_slot_id']);
            $table->dropColumn(['excused_at', 'reminded_24h_at', 'reminded_2h_at']);
        });

        Schema::table('time_slots', function (Blueprint $table) {
            $table->dropIndex(['starts_at']);
            $table->dropIndex(['ends_at']);
            $table->dropColumn(['starts_at', 'ends_at']);
        });
    }
};

