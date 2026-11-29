<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->string('source')->default('admin');
            $table->string('device_id', 100)->nullable();
            $table->timestamp('consent_accepted_at')->nullable();
            $table->timestamp('liveness_verified_at')->nullable();
        });
        Schema::create('face_enrollment_challenges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('employee_id')->constrained();
            $table->unsignedBigInteger('token_id');
            $table->string('device_id', 100);
            $table->string('nonce', 64);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->string('outcome')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('face_enrollment_challenges');
        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->dropColumn(['source', 'device_id', 'consent_accepted_at', 'liveness_verified_at']);
        });
    }
};
