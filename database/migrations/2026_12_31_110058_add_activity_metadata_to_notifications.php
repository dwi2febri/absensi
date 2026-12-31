<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            if (! Schema::hasColumn('notifications', 'event_type')) {
                $table->string('event_type', 64)->default('general');
            }
            if (! Schema::hasColumn('notifications', 'subject_type')) {
                $table->string('subject_type', 32)->nullable();
            }
            if (! Schema::hasColumn('notifications', 'subject_id')) {
                $table->unsignedBigInteger('subject_id')->nullable();
            }
            if (! Schema::hasColumn('notifications', 'event_key')) {
                $table->string('event_key', 64)->nullable();
            }
            if (! Schema::hasColumn('notifications', 'push_requested_at')) {
                $table->timestamp('push_requested_at')->nullable();
            }
            if (! Schema::hasColumn('notifications', 'push_prepared_at')) {
                $table->timestamp('push_prepared_at')->nullable();
            }
        });
        if (! Schema::hasIndex('notifications', 'notifications_event_key_unique')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->unique('event_key', 'notifications_event_key_unique'));
        }
        if (! Schema::hasIndex('notifications', 'notifications_subject_index')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->index(['subject_type', 'subject_id', 'event_type'], 'notifications_subject_index'));
        }
        if (! Schema::hasIndex('notifications', 'notifications_push_pending_index')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->index(['push_prepared_at', 'push_requested_at'], 'notifications_push_pending_index'));
        }
        if (! Schema::hasTable('notification_broadcasts')) {
            Schema::create('notification_broadcasts', function (Blueprint $table): void {
                $table->id();
                $table->string('subject_type', 32);
                $table->unsignedBigInteger('subject_id');
                $table->unsignedBigInteger('last_employee_id')->default(0);
                $table->unsignedBigInteger('max_employee_id');
                $table->string('status', 20)->default('pending')->index();
                $table->timestamps();
                $table->unique(['subject_type', 'subject_id']);
            });
        }
        DB::table('application_settings')->insertOrIgnore(['key' => 'activity_notifications_started_at', 'value' => json_encode(now()->toIso8601String(), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('application_settings')->where('key', 'activity_notifications_started_at')->delete();
        Schema::dropIfExists('notification_broadcasts');
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropUnique(['event_key']);
            $table->dropIndex('notifications_subject_index');
            $table->dropIndex('notifications_push_pending_index');
            $table->dropColumn(['event_type', 'subject_type', 'subject_id', 'event_key', 'push_requested_at', 'push_prepared_at']);
        });
    }
};
