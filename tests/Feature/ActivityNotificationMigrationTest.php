<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ActivityNotifications;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ActivityNotificationMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_31_110058_add_activity_metadata_to_notifications.php');
    }

    public function test_retry_after_schema_creation_stores_valid_json_and_preserves_existing_records(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $notificationId = DB::table('notifications')->insertGetId(['user_id' => $user->id, 'title' => 'Tetap tersimpan', 'body' => 'Data existing', 'created_at' => now(), 'updated_at' => now()]);
        $publicationId = DB::table('notification_broadcasts')->insertGetId(['subject_type' => 'announcement', 'subject_id' => 123, 'max_employee_id' => 10, 'last_employee_id' => 5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('application_settings')->where('key', 'activity_notifications_started_at')->delete();

        $this->migration()->up();

        $stored = DB::table('application_settings')->where('key', 'activity_notifications_started_at')->value('value');
        $this->assertSame(now()->toIso8601String(), json_decode($stored, true, flags: JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('notifications', ['id' => $notificationId, 'title' => 'Tetap tersimpan']);
        $this->assertDatabaseHas('notification_broadcasts', ['id' => $publicationId, 'last_employee_id' => 5]);
        $this->travel(1)->days();
        $this->migration()->up();
        $this->assertSame($stored, DB::table('application_settings')->where('key', 'activity_notifications_started_at')->value('value'));
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('notification_broadcasts', 1);
    }

    public function test_partial_schema_can_be_completed_without_recreating_existing_columns(): void
    {
        $this->migration()->down();
        $user = User::factory()->create();
        DB::table('notifications')->insert(['user_id' => $user->id, 'title' => 'Sebelum retry', 'body' => 'Data existing', 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('notifications', fn (Blueprint $table) => $table->string('event_type', 64)->default('general'));

        $this->migration()->up();
        $this->migration()->up();
        app(ActivityNotifications::class)->send($user->id, 'request.approved', 'Keputusan', 'Disetujui', eventKey: 'migration-retry');

        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseHas('notifications', ['title' => 'Sebelum retry', 'event_type' => 'general']);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'event_type' => 'request.approved']);
    }
}
