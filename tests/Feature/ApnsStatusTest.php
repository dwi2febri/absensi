<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InternalApiDocumentation;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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
}
