<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->timestamp('check_in_at')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('attendance_sessions')->whereNull('check_in_at')->exists()) {
            throw new RuntimeException('Masih ada Clock Out tanpa Clock In. Selesaikan koreksi kehadiran sebelum rollback.');
        }
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->timestamp('check_in_at')->nullable(false)->change();
        });
    }
};
