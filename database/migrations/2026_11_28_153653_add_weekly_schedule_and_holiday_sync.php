<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->json('weekdays')->nullable();
        });
        Schema::create('weekly_schedule_activations', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from')->unique();
            $table->foreignId('shift_id')->constrained();
            $table->json('shift_snapshot');
            $table->json('weekdays');
            $table->foreignId('activated_by')->constrained('users');
            $table->timestamps();
        });
        Schema::table('holidays', function (Blueprint $table) {
            $table->string('source')->nullable();
        });
        Schema::create('holiday_syncs', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->string('status');
            $table->string('provider')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_syncs');
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn('source');
        });
        Schema::dropIfExists('weekly_schedule_activations');
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('weekdays');
        });
    }
};
