<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\ActivityNotifications;
use App\Services\InternalApiDocumentation;
use App\Services\PushDelivery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApnsStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_global_admin_can_monitor_apns_without_exposing_credentials(): void
    {
        config(['services.apns.enabled' => true, 'services.apns.key_id' => 'private-key-id', 'services.apns.team_id' => 'private-team-id']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $response = $this->actingAs($admin)->get('/admin/settings');
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.apnsStatus.enabled', true)
            ->where('data.apnsStatus.tables_ready', true)
            ->where('data.apnsStatus.credentials_set', true)
            ->where('data.apnsStatus.devices', 0)
            ->where('data.apnsStatus.recent', [])
            ->missing('data.apnsStatus.key_id')->missing('data.apnsStatus.key_path')->missing('data.apnsStatus.team_id'));
        $this->assertStringNotContainsString('private-key-id', $response->getContent());
        $this->assertStringNotContainsString('private-team-id', $response->getContent());
    }

    public function test_scoped_admin_cannot_read_global_push_monitoring(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.apnsStatus', null));
    }

    public function test_push_endpoints_are_documented_with_request_bodies_and_new_badges(): void
    {
        $endpoints = collect(app(InternalApiDocumentation::class)->documentation()['endpoints'])->where('path', '/api/v1/devices/push-token');
        $this->assertCount(2, $endpoints);
        foreach ($endpoints as $endpoint) {
            $this->assertTrue($endpoint['authenticated']);
            $this->assertTrue($endpoint['is_new']);
            $schema = $endpoint['requestBody']['content']['application/json']['schema'];
            $this->assertContains('device_id', $schema['required']);
            if ($endpoint['method'] === 'POST') {
                $this->assertContains('token', $schema['required']);
                $this->assertArrayHasKey('503', $endpoint['responses']);
            } else {
                $this->assertSame(['device_id'], $schema['required']);
                $this->assertArrayHasKey('204', $endpoint['responses']);
            }
        }
    }

    public function test_delivery_history_displays_wib_across_midnight_without_changing_stored_timestamps(): void
    {
        $this->freezeTime();
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'wib-phone', 'name' => 'iPhone', 'platform' => 'ios']);
        $user = User::findOrFail($employee->user_id);
        $access = $user->createToken('iOS');
        DB::table('push_tokens')->insert(['user_id' => $user->id, 'personal_access_token_id' => $access->accessToken->id,
            'device_id' => 'wib-phone', 'environment' => 'development', 'token_hash' => hash('sha256', 'test'),
            'token_encrypted' => 'unused-in-display-test', 'created_at' => now(), 'updated_at' => now()]);
        $notification = app(ActivityNotifications::class)->send($user->id, 'general', 'Test', 'Test');
        config(['services.apns.enabled' => true]);
        app(PushDelivery::class)->enqueue($notification);
        $id = DB::table('push_deliveries')->value('id');
        DB::table('push_deliveries')->where('id', $id)->update(['created_at' => '2026-12-31 17:59:59', 'sent_at' => '2026-12-31 18:00:01', 'status' => 'sent']);
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.apnsStatus.recent.0.created_at', '2027-01-01 00:59:59')
            ->where('data.apnsStatus.recent.0.sent_at', '2027-01-01 01:00:01'));
        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'created_at' => '2026-12-31 17:59:59', 'sent_at' => '2026-12-31 18:00:01']);
        DB::table('push_deliveries')->where('id', $id)->update(['sent_at' => null, 'status' => 'pending']);
        $this->get('/admin/settings')->assertInertia(fn (Assert $page) => $page->where('data.apnsStatus.recent.0.sent_at', null));
    }
}
