<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->index(['attendance_session_id', 'action', 'id'], 'attendance_events_session_action_id_index');
            $table->dropUnique(['attendance_session_id', 'action']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->unique(['attendance_session_id', 'action']);
            $table->dropIndex('attendance_events_session_action_id_index');
        });
    }
};
