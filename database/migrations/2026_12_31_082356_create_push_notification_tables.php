<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 100);
            $table->string('environment', 16);
            $table->string('token_hash', 64);
            $table->text('token_encrypted');
            $table->timestamps();
            $table->unique(['token_hash', 'environment']);
            $table->unique(['user_id', 'device_id', 'environment']);
        });
        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('notification_id')->constrained()->cascadeOnDelete();
            $table->foreignId('push_token_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('failure_reason', 64)->nullable();
            $table->timestamps();
            $table->unique(['notification_id', 'push_token_id']);
            $table->index(['status', 'processing_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_tokens');
    }
};
