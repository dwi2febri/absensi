<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmployeeSsoPasswordTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.employee_sso' => ['enabled' => true, 'url' => 'https://sso.test', 'app' => 'ruang_hadir', 'token' => 'test-app-key']]);
        Http::preventStrayRequests();
    }

    public function test_password_recovery_requires_otp_uses_latest_token_and_consumes_recovery_once(): void
    {
        Http::fake([
            'https://sso.test/api/auth/forgot-password' => Http::response(['status' => 200, 'data' => ['otp_token' => 'hidden-first-otp-token']]),
            'https://sso.test/api/auth/resend-otp' => Http::response(['status' => 200, 'data' => ['otp_token' => 'hidden-new-otp-token']]),
            'https://sso.test/api/auth/verify-otp' => Http::response(['status' => 200, 'data' => ['reset_token' => 'hidden-reset-token']]),
            'https://sso.test/api/auth/reset-password' => Http::response(['status' => 200]),
        ]);
        $prefix = '/api/v1/auth/password/';
        $address = 'employee@example.test';
        $response = $this->postJson($prefix.'forgot', ['email' => $address])->assertOk();
        $this->assertStringNotContainsString('hidden-first-otp-token', $response->getContent());
        $recovery = ['recovery_id' => $response->json('recovery_id')];
        $reset = $recovery + ['password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'];

        $this->postJson($prefix.'reset', $reset)->assertUnprocessable()->assertJsonPath('error.code', 'SSO_RECOVERY_EXPIRED');
        $this->postJson($prefix.'resend', $recovery)->assertTooManyRequests();
        $this->travel(61)->seconds();
        $this->postJson($prefix.'resend', $recovery)->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson($prefix.'verify', $recovery + ['otp_code' => '123456'])->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson($prefix.'reset', $reset)->assertOk()->assertExactJson(['ok' => true]);
        $this->postJson($prefix.'reset', $reset)->assertUnprocessable();

        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/resend-otp') && $request['email'] === $address);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/verify-otp') && $request['otp_token'] === 'hidden-new-otp-token');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/reset-password')
            && $request['reset_token'] === 'hidden-reset-token' && $request['new_password'] === 'new-secret-123');
    }

    public function test_unrecognized_email_uses_the_same_response_and_cannot_verify(): void
    {
        Http::fake(['https://sso.test/api/auth/forgot-password' => Http::response(['status' => 404], 404)]);
        $response = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'unknown@example.test'])->assertOk()->assertJsonStructure(['recovery_id']);
        $this->postJson('/api/v1/auth/password/verify', ['recovery_id' => $response->json('recovery_id'), 'otp_code' => '123456'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'SSO_OTP_INVALID');
        Http::assertSentCount(1);
    }

    public function test_password_change_reauthenticates_the_signed_in_employee_and_keeps_the_local_password(): void
    {
        $user = User::factory()->create(['role' => 'pegawai', 'active' => true]);
        Employee::factory()->create(['simpeg_id' => 'api:102-001', 'nip' => '102-001', 'user_id' => $user->id, 'active' => true]);
        $active = $user->createToken('current', ['mobile']);
        $other = $user->createToken('other', ['mobile']);
        $hash = $user->password;
        Http::fake([
            'https://sso.test/api/auth/login' => Http::sequence()
                ->push(['status' => 401], 401)
                ->push(['status' => 200, 'data' => ['token' => 'sso-jwt-test-value', 'employee_id' => '102-001']]),
            'https://sso.test/api/auth/change-password' => Http::response(['status' => 200]),
        ]);
        $body = ['current_password' => 'old-secret', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'];
        $this->putJson('/api/v1/me/password', $body)->assertUnauthorized();
        $this->withToken($active->plainTextToken)->putJson('/api/v1/me/password', $body)->assertUnprocessable();
        $this->assertModelExists($other->accessToken);
        $this->putJson('/api/v1/me/password', $body)->assertNoContent();
        $this->assertModelExists($active->accessToken);
        $this->assertModelMissing($other->accessToken);
        $this->assertSame($hash, $user->fresh()->password);

        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/login') && $request['id_peg'] === '102-001');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/change-password')
            && $request->hasHeader('Authorization', 'Bearer sso-jwt-test-value')
            && $request->hasHeader('App', 'ruang_hadir')
            && $request['old_password'] === 'old-secret'
            && $request['new_password'] === 'new-secret-123');
    }
}
