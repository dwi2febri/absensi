<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmployeeSsoLoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_api_synced_employee_signs_in_with_the_provider_employee_id(): void
    {
        config(['services.employee_sso' => [
            'enabled' => true, 'url' => 'https://sso.test', 'app' => 'ruang_hadir', 'token' => 'test-app-key',
        ]]);
        Http::preventStrayRequests();
        Http::fake(['https://sso.test/api/auth/login' => Http::response([
            'data' => ['token' => 'test-external-token', 'employee_id' => '102-001'],
        ])]);
        $employee = Employee::factory()->create(['simpeg_id' => 'api:102-001', 'nip' => '102-001']);

        $this->postJson('/api/v1/auth/login', [
            'login' => '102-001', 'password' => 'test-sso-password',
            'device' => ['device_id' => 'test-web', 'name' => 'PWA', 'platform' => 'web'],
        ])->assertOk()->assertJsonPath('profile.data.id', $employee->id);

        Http::assertSent(fn ($request) => $request['id_peg'] === '102-001');
        $this->assertSame('api:102-001', $employee->fresh()->simpeg_id);
    }

    public function test_employee_sso_maps_simpeg_identity_and_rejects_local_credentials_after_sso_failure(): void
    {
        config(['services.employee_sso' => [
            'enabled' => true, 'url' => 'https://sso.test', 'app' => 'ruang_hadir',
            'token' => 'test-app-key', 'ca_bundle' => null,
        ]]);
        Http::preventStrayRequests();
        Http::fake(['https://sso.test/api/auth/login' => Http::sequence()
            ->push(['data' => ['token' => 'test-external-token', 'employee_id' => '102-001']])
            ->push(['status' => 401])
            ->push(['data' => ['token' => 'test-external-token', 'employee_id' => 'other-id']])
            ->pushStatus(503)]);

        $user = User::factory()->create(['role' => 'pegawai', 'active' => true, 'password' => '102-001', 'initial_password' => true]);
        $employee = Employee::factory()->create(['simpeg_id' => '102-001', 'nip' => 'official-nip', 'user_id' => $user->id, 'active' => true]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => '102-001', 'password' => 'sso-password',
            'device' => ['device_id' => 'test-web', 'name' => 'PWA', 'platform' => 'web'],
        ])->assertOk()
            ->assertJsonPath('profile.data.id', $employee->id)
            ->assertJsonPath('profile.password_managed_by_sso', true)
            ->assertJsonPath('initial_password', false);
        $this->assertStringNotContainsString('test-external-token', $response->getContent());
        Http::assertSent(fn ($request) => $request->hasHeader('App', 'ruang_hadir')
            && $request->hasHeader('X-App-Token', 'test-app-key')
            && $request['id_peg'] === '102-001' && $request['password'] === 'sso-password');

        $credentials = ['login' => '102-001', 'password' => '102-001'];
        $this->postJson('/api/v1/auth/login', $credentials)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $credentials)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $credentials)->assertServiceUnavailable();
        $employee->update(['active' => false]);
        $this->postJson('/api/v1/auth/login', $credentials)->assertUnauthorized();
        Http::assertSentCount(4);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
