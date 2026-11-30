<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_locations', function (Blueprint $table): void {
            $table->boolean('assignment_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('attendance_locations', function (Blueprint $table): void {
            $table->dropColumn('assignment_only');
        });
    }
};
