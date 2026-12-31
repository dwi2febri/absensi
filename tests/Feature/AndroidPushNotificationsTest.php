<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\ActivityNotifications;
use App\Services\ApnsClient;
use App\Services\ApnsStatus;
use App\Services\FcmAccessToken;
use App\Services\FcmClient;
use App\Services\PushDelivery;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AndroidPushNotificationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array{Employee, string} */
    private function android(): array
    {
        config(['services.fcm.enabled' => true, 'services.apns.enabled' => false, 'services.fcm.project_id' => 'semar-push']);
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'android-test', 'name' => 'Android', 'platform' => 'android']);

        return [$employee, User::findOrFail($employee->user_id)->createToken('Android', ['*'], now()->addDay())->plainTextToken];
    }

    private function register(string $access, string $token = 'FCM_Test:ABC_def-123456789012345678901234567890'): void
    {
        $this->withToken($access)->postJson('/api/v1/devices/push-token', ['provider' => 'fcm', 'device_id' => 'android-test', 'token' => $token])->assertOk()->assertExactJson(['data' => ['registered' => true]]);
    }

    public function test_android_tokens_are_authenticated_encrypted_case_sensitive_rotated_and_revoked_on_logout(): void
    {
        [$employee, $access] = $this->android();
        $this->postJson('/api/v1/devices/push-token', ['provider' => 'fcm'])->assertUnauthorized();
        $this->register($access);
        $stored = DB::table('push_tokens')->first();
        $this->assertSame('FCM_Test:ABC_def-123456789012345678901234567890', Crypt::decryptString($stored->token_encrypted));
        $this->assertSame('fcm', $stored->provider);
        $this->assertSame('android', $stored->environment);
        $this->register($access, 'FCM_New:ABC_def-123456789012345678901234567890');
        $this->assertDatabaseCount('push_tokens', 1);
        $this->assertDatabaseHas('push_tokens', ['user_id' => $employee->user_id, 'token_hash' => hash('sha256', 'FCM_New:ABC_def-123456789012345678901234567890')]);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_android_registration_rejects_foreign_devices_invalid_tokens_and_client_environment(): void
    {
        [, $access] = $this->android();
        $payload = ['provider' => 'fcm', 'device_id' => 'android-test', 'token' => str_repeat('a', 64)];
        $this->withToken($access)->postJson('/api/v1/devices/push-token', [...$payload, 'device_id' => 'foreign'])->assertForbidden();
        $this->postJson('/api/v1/devices/push-token', [...$payload, 'token' => 'bad token'])->assertUnprocessable();
        $this->postJson('/api/v1/devices/push-token', [...$payload, 'environment' => 'production'])->assertUnprocessable();
        config(['services.fcm.enabled' => false]);
        $this->postJson('/api/v1/devices/push-token', $payload)->assertServiceUnavailable();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_android_cannot_register_apns_and_ios_cannot_register_fcm(): void
    {
        [$employee, $access] = $this->android();
        config(['services.apns.enabled' => true]);
        $this->withToken($access)->postJson('/api/v1/devices/push-token', ['device_id' => 'android-test', 'token' => str_repeat('a', 64), 'environment' => 'production'])->assertForbidden();
        EmployeeDevice::where('employee_id', $employee->id)->update(['platform' => 'ios']);
        $this->postJson('/api/v1/devices/push-token', ['provider' => 'fcm', 'device_id' => 'android-test', 'token' => str_repeat('a', 64)])->assertForbidden();
    }

    public function test_existing_activity_events_queue_and_send_android_push_while_apns_is_disabled(): void
    {
        Http::preventStrayRequests();
        Queue::fake([SendPushNotification::class]);
        [$employee, $access] = $this->android();
        $this->register($access);
        $this->mock(FcmAccessToken::class)->shouldReceive('token')->once()->andReturn('oauth-test');
        Http::fake(['https://fcm.googleapis.com/v1/projects/semar-push/messages:send' => Http::response(['name' => 'projects/semar-push/messages/123'])]);
        $id = app(ActivityNotifications::class)->send($employee->user_id, 'request.approved', 'Privat', 'Jangan kirim rincian sensitif');
        Queue::assertPushed(SendPushNotification::class);
        $this->assertDatabaseHas('notifications', ['id' => $id, 'push_prepared_at' => now()]);
        (new SendPushNotification((int) DB::table('push_deliveries')->value('id')))->handle(app(ApnsClient::class));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer oauth-test') && $request['message']['data']['notification_id'] === (string) $id
            && $request['message']['data']['title'] === 'Pengajuan disetujui' && ! str_contains($request->body(), 'sensitif') && ! isset($request['message']['notification']));
        $this->assertDatabaseHas('push_deliveries', ['notification_id' => $id, 'status' => 'sent']);
    }

    public function test_revoked_android_device_cancels_queued_delivery_without_contacting_google(): void
    {
        Http::preventStrayRequests();
        Queue::fake([SendPushNotification::class]);
        [$employee, $access] = $this->android();
        $this->register($access);
        app(ActivityNotifications::class)->send($employee->user_id, 'request.approved', 'Test', 'Test');
        EmployeeDevice::where('employee_id', $employee->id)->update(['active' => false]);
        (new SendPushNotification((int) DB::table('push_deliveries')->value('id')))->handle(app(ApnsClient::class));
        Http::assertNothingSent();
        $this->assertDatabaseHas('push_deliveries', ['status' => 'cancelled']);
    }

    public function test_fcm_rejections_are_sanitized_and_temporary_errors_are_retryable(): void
    {
        config(['services.fcm.project_id' => 'semar-push']);
        Http::preventStrayRequests();
        $this->mock(FcmAccessToken::class)->shouldReceive('token')->times(3)->andReturn('oauth-test');
        Http::fake(['https://fcm.googleapis.com/v1/projects/semar-push/messages:send' => Http::sequence()
            ->push(['error' => ['details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404)
            ->push(['error' => ['message' => 'DO_NOT_PRINT_SECRET']], 403)->push([], 503)]);
        $client = app(FcmClient::class);
        $this->assertSame(['sent' => false, 'invalid' => true, 'reason' => 'FCM:UNREGISTERED'], $client->send('test-token', 1));
        $this->assertSame('FCMHTTP403', $client->send('test-token', 1)['reason']);
        $this->expectExceptionMessage('FCM temporarily unavailable.');
        $client->send('test-token', 1);
    }

    public function test_service_account_authentication_signs_expected_claims_and_caches_oauth_without_exposing_credentials(): void
    {
        Http::preventStrayRequests();
        config(['services.fcm.project_id' => 'semar-push']);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $public = openssl_pkey_get_details($key)['key'];
        $path = tempnam(sys_get_temp_dir(), 'fcm-test-');
        file_put_contents($path, json_encode(['type' => 'service_account', 'project_id' => 'semar-push', 'client_email' => 'push@semar-push.iam.gserviceaccount.com', 'private_key' => $private]));
        config(['services.fcm.credentials_path' => $path]);
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-oauth-only', 'expires_in' => 3600])]);
        try {
            $this->assertSame('test-oauth-only', app(FcmAccessToken::class)->token());
            $this->assertSame('test-oauth-only', app(FcmAccessToken::class)->token());
            Http::assertSent(function ($request) use ($public): bool {
                $claims = JWT::decode($request['assertion'], new Key($public, 'RS256'));

                return $claims->iss === 'push@semar-push.iam.gserviceaccount.com' && $claims->aud === 'https://oauth2.googleapis.com/token'
                    && $claims->scope === 'https://www.googleapis.com/auth/firebase.messaging';
            });
            Http::assertSentCount(1);
        } finally {
            unlink($path);
        }
    }

    public function test_missing_service_account_fails_safely_without_contacting_google(): void
    {
        Http::preventStrayRequests();
        config(['services.fcm.credentials_path' => public_path('index.php')]);
        try {
            app(FcmAccessToken::class)->token();
            $this->fail('A public file must never be used as service account credentials.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('FCM credentials are not configured in private storage.', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_disabled_fcm_is_not_redispatched_and_apns_dashboard_does_not_count_android_deliveries(): void
    {
        Queue::fake([SendPushNotification::class]);
        [$employee, $access] = $this->android();
        $this->register($access);
        $id = DB::table('notifications')->insertGetId(['user_id' => $employee->user_id, 'title' => 'Test', 'body' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        app(PushDelivery::class)->enqueue($id);
        config(['services.fcm.enabled' => false, 'services.apns.enabled' => true]);
        app(PushDelivery::class)->dispatchPending($id);
        Queue::assertNotPushed(SendPushNotification::class);
        $status = app(ApnsStatus::class)->summary();
        $this->assertSame(0, $status['devices']);
        $this->assertSame([], $status['recent']);
        $this->assertSame([], $status['counts']);
    }
}
