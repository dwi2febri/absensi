<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileNotificationTimestampTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function notification(User $user, array $timestamps = []): int
    {
        return DB::table('notifications')->insertGetId([
            'user_id' => $user->id, 'title' => 'Pengumuman baru', 'body' => 'Informasi',
            'created_at' => '2026-12-31 17:59:59', 'updated_at' => '2026-12-31 18:00:01',
            'event_type' => 'announcement.published', 'subject_type' => 'announcement', 'subject_id' => 42,
            ...$timestamps,
        ]);
    }

    public function test_inbox_returns_explicit_utc_timestamps_that_convert_to_wib_without_modifying_stored_time(): void
    {
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $id = $this->notification($user, ['push_requested_at' => '2026-12-31 18:00:02', 'push_prepared_at' => '2026-12-31 18:00:03']);
        $other = User::factory()->create();
        $this->notification($other);
        $response = $this->withToken($user->createToken('mobile')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.created_at', '2026-12-31T17:59:59+00:00')
            ->assertJsonPath('data.0.updated_at', '2026-12-31T18:00:01+00:00')
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.push_requested_at', '2026-12-31T18:00:02+00:00')
            ->assertJsonPath('data.0.push_prepared_at', '2026-12-31T18:00:03+00:00')
            ->assertJsonPath('data.0.event_type', 'announcement.published')
            ->assertJsonPath('data.0.subject_id', 42);
        $this->assertSame('2027-01-01 00:59:59', CarbonImmutable::parse($response->json('data.0.created_at'))->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('notifications', ['id' => $id, 'created_at' => '2026-12-31 17:59:59', 'updated_at' => '2026-12-31 18:00:01', 'read_at' => null]);
    }

    public function test_read_timestamp_is_serialized_in_utc_and_other_users_notifications_cannot_be_marked_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01T01:05:06+07:00'));
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $id = $this->notification($user);
        $other = $this->notification(User::factory()->create());
        $this->withToken($user->createToken('mobile')->plainTextToken)->postJson('/api/v1/notifications/'.$id.'/read')->assertNoContent();
        $this->postJson('/api/v1/notifications/'.$other.'/read')->assertNoContent();
        $response = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.read_at', '2026-12-31T18:05:06+00:00')
            ->assertJsonPath('data.0.push_requested_at', null)->assertJsonPath('data.0.push_prepared_at', null);
        $this->assertSame('2027-01-01 01:05:06', CarbonImmutable::parse($response->json('data.0.read_at'))->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('notifications', ['id' => $other, 'read_at' => null]);
    }

    public function test_timestamp_conversion_preserves_pagination_order_and_authentication(): void
    {
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $first = $this->notification($user);
        for ($index = 0; $index < 20; $index++) {
            $this->notification($user);
        }
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $token = $user->createToken('mobile')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(20, 'data')
            ->assertJsonPath('total', 21)->assertJsonPath('per_page', 20);
        $this->getJson('/api/v1/notifications?page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('current_page', 2)->assertJsonPath('data.0.id', $first)
            ->assertJsonPath('data.0.created_at', '2026-12-31T17:59:59+00:00');
    }
}
