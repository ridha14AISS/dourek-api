<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dossiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('citizen_id')->constrained('users')->cascadeOnDelete();
            $table->string('receipt_number', 30)->nullable()->unique();
            $table->string('document_type', 30);
            $table->string('reason', 20);
            $table->date('birth_date');
            $table->string('birth_place');
            $table->string('address');
            $table->string('status', 20)->default('waiting');
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['citizen_id', 'document_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dossiers');
    }
};