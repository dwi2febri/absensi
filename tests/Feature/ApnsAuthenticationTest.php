<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\ApnsClient;
use App\Services\ApnsFailureReason;
use App\Services\ApnsProviderToken;
use App\Services\ApnsStatus;
use App\Services\PushDelivery;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ApnsAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_apple_403_reason_is_preserved_without_leaking_unrecognised_response_data(): void
    {
        Http::preventStrayRequests();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->times(3)->andReturn('provider-placeholder')
            ->shouldReceive('invalidate')->once();
        $token = str_repeat('a', 64);
        Http::fake(['https://api.sandbox.push.apple.com/3/device/'.$token => Http::sequence()
            ->push(['reason' => 'InvalidProviderToken'], 403)
            ->push(['reason' => 'BadEnvironmentKeyIdInToken'], 403)
            ->push(['reason' => 'secret-value-should-never-appear'], 403)]);
        $client = app(ApnsClient::class);
        $first = $client->send($token, 'development', 'test-delivery', 1);
        $this->assertSame(['sent' => false, 'invalid' => false, 'reason' => 'APNsHTTP403:InvalidProviderToken'], $first);
        $second = $client->send($token, 'development', 'test-delivery', 1);
        $this->assertSame('APNsHTTP403:BadEnvironmentKeyIdInToken', $second['reason']);
        $third = $client->send($token, 'development', 'test-delivery', 1);
        $this->assertSame('APNsHTTP403:UnknownReason', $third['reason']);
        Http::assertSentCount(3);
    }

    public function test_rotating_key_contents_at_the_same_path_cannot_reuse_cached_provider_authentication(): void
    {
        $this->freezeTime();
        $path = tempnam(sys_get_temp_dir(), 'semar-apns-rotate-');
        try {
            config(['services.apns.key_path' => $path, 'services.apns.key_id' => ' TESTKEY123 ', 'services.apns.team_id' => ' TESTTEAM12 ']);
            $firstKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_pkey_export($firstKey, $private);
            file_put_contents($path, $private);
            $provider = app(ApnsProviderToken::class);
            $first = $provider->token();
            $this->assertSame('TESTTEAM12', JWT::decode($first, new Key(openssl_pkey_get_details($firstKey)['key'], 'ES256'))->iss);
            $this->assertSame($first, $provider->token());
            $headers = json_decode(JWT::urlsafeB64Decode(explode('.', $first)[0]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('TESTKEY123', $headers['kid']);
            $this->assertSame('ES256', $headers['alg']);

            $secondKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_pkey_export($secondKey, $private);
            file_put_contents($path, $private);
            $second = $provider->token();
            $this->assertNotSame($first, $second);
            $this->assertSame('TESTTEAM12', JWT::decode($second, new Key(openssl_pkey_get_details($secondKey)['key'], 'ES256'))->iss);
        } finally {
            unlink($path);
        }
    }

    /** @return array{int, int} */
    private function failedDelivery(): array
    {
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'iphone-retry', 'name' => 'iPhone', 'platform' => 'ios']);
        $user = User::findOrFail($employee->user_id);
        $access = $user->createToken('iOS');
        $pushId = DB::table('push_tokens')->insertGetId(['user_id' => $user->id, 'personal_access_token_id' => $access->accessToken->id,
            'device_id' => 'iphone-retry', 'environment' => 'production', 'token_hash' => hash('sha256', str_repeat('a', 64)),
            'token_encrypted' => Crypt::encryptString(str_repeat('a', 64)), 'created_at' => now(), 'updated_at' => now()]);
        $notificationId = DB::table('notifications')->insertGetId(['user_id' => $user->id, 'title' => 'Uji', 'body' => 'Isi privat', 'created_at' => now(), 'updated_at' => now()]);
        app(PushDelivery::class)->enqueue($notificationId);
        $deliveryId = (int) DB::table('push_deliveries')->where('push_token_id', $pushId)->value('id');

        return [$deliveryId, $pushId];
    }

    public function test_failed_authentication_can_be_retried_once_through_database_worker_after_configuration_is_corrected(): void
    {
        config(['services.apns.enabled' => true, 'services.apns.queue_connection' => 'database']);
        Http::preventStrayRequests();
        [$id, $pushId] = $this->failedDelivery();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->twice()->andReturn('old-provider', 'correct-provider')
            ->shouldReceive('invalidate')->twice();
        Http::fake(['https://api.push.apple.com/3/device/'.str_repeat('a', 64) => Http::sequence()
            ->push(['reason' => 'InvalidProviderToken'], 403)->push([], 200)]);
        (new SendPushNotification($id))->handle(app(ApnsClient::class));
        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'status' => 'failed', 'failure_reason' => 'APNsHTTP403:InvalidProviderToken']);
        $this->assertDatabaseHas('push_tokens', ['id' => $pushId]);
        $this->artisan('push:retry-failed', ['delivery' => (string) $id])->assertExitCode(0);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'push', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--max-jobs' => 1])->assertExitCode(0);
        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'status' => 'sent', 'failure_reason' => null]);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertSentCount(2);
        $this->artisan('push:retry-failed', ['delivery' => (string) $id])->assertExitCode(1);
    }

    public function test_admin_diagnostics_only_expose_known_reasons_and_helpful_guidance(): void
    {
        config(['services.apns.enabled' => true]);
        [$id] = $this->failedDelivery();
        DB::table('push_deliveries')->where('id', $id)->update(['status' => 'failed', 'failure_reason' => 'APNsHTTP403:BadEnvironmentKeyIdInToken']);
        $row = app(ApnsStatus::class)->summary()['recent'][0];
        $this->assertSame('APNsHTTP403:BadEnvironmentKeyIdInToken', $row['failure_reason']);
        $this->assertStringContainsString('environment', $row['failure_hint']);
        DB::table('push_deliveries')->where('id', $id)->update(['failure_reason' => 'secret-message']);
        $row = app(ApnsStatus::class)->summary()['recent'][0];
        $this->assertNull($row['failure_reason']);
        $this->assertNull($row['failure_hint']);
        $this->assertNull(ApnsFailureReason::safe('APNsHTTP403:secret message with spaces'));
    }

    public function test_retry_requires_an_explicit_failed_delivery_and_async_queue(): void
    {
        config(['services.apns.enabled' => true]);
        Queue::fake([SendPushNotification::class]);
        $this->artisan('push:retry-failed', ['delivery' => 'all'])->assertExitCode(1);
        $this->artisan('push:retry-failed', ['delivery' => '999'])->assertExitCode(1);
        config(['services.apns.queue_connection' => 'sync']);
        $this->artisan('push:retry-failed', ['delivery' => '1'])->assertExitCode(1);
        Queue::assertNothingPushed();
    }

    public function test_direct_diagnosis_distinguishes_proxy_responses_without_exposing_tokens_or_raw_body(): void
    {
        config(['services.apns.enabled' => true]);
        Http::preventStrayRequests();
        [$id] = $this->failedDelivery();
        DB::table('push_deliveries')->where('id', $id)->update(['status' => 'failed']);
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->once()->andReturn('provider-secret')
            ->shouldReceive('invalidate')->once();
        Http::fake(['https://api.push.apple.com/3/device/'.str_repeat('a', 64) => Http::response('<html>private proxy diagnostic</html>', 403, ['server' => 'nginx'])]);

        $this->artisan('push:diagnose', ['delivery' => (string) $id])->expectsOutputToContain('NonJsonResponse')->assertExitCode(1);

        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'status' => 'failed', 'failure_reason' => 'APNsHTTP403:NonJsonResponse']);
        Http::assertSentCount(1);
        $code = DB::table('push_deliveries')->where('id', $id)->value('failure_reason');
        $this->assertStringNotContainsString('private proxy diagnostic', $code);
        $this->assertStringNotContainsString('provider-secret', $code);
    }

    public function test_direct_diagnosis_preserves_account_revocation_checks(): void
    {
        config(['services.apns.enabled' => true]);
        Http::preventStrayRequests();
        [$id, $pushId] = $this->failedDelivery();
        DB::table('push_deliveries')->where('id', $id)->update(['status' => 'failed']);
        DB::table('employee_devices')->update(['active' => false]);
        $this->mock(ApnsProviderToken::class)->shouldReceive('invalidate')->once();
        $this->artisan('push:diagnose', ['delivery' => (string) $id])->assertExitCode(1);
        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'status' => 'cancelled']);
        Http::assertNothingSent();
    }

    public function test_direct_diagnosis_signing_failure_leaves_delivery_retryable_without_printing_secret_exception(): void
    {
        config(['services.apns.enabled' => true]);
        Http::preventStrayRequests();
        [$id] = $this->failedDelivery();
        DB::table('push_deliveries')->where('id', $id)->update(['status' => 'failed']);
        $this->mock(ApnsProviderToken::class)->shouldReceive('invalidate')->once()
            ->shouldReceive('token')->once()->andThrow(new \RuntimeException('secret error from signing'));
        $this->artisan('push:diagnose', ['delivery' => (string) $id])->expectsOutputToContain('LocalSigningOrTransportFailure')->assertExitCode(1);
        $this->assertDatabaseHas('push_deliveries', ['id' => $id, 'status' => 'failed', 'failure_reason' => 'LocalSigningOrTransportFailure']);
        Http::assertNothingSent();
    }

    public function test_known_reasons_are_normalized_and_new_reason_identifiers_remain_visible(): void
    {
        $this->assertSame('APNsHTTP403:InvalidProviderToken', ApnsFailureReason::code(403, "  invalidprovidertoken\r\n"));
        $this->assertSame('APNsHTTP403:EnvironmentNotAllowed', ApnsFailureReason::code(403, 'EnvironmentNotAllowed'));
        $this->assertSame('APNsHTTP403:EnvironmentNotAllowed', ApnsFailureReason::safe('APNsHTTP403:EnvironmentNotAllowed'));
        foreach (['private message with spaces', str_repeat('a', 64), 'eyJhbGci.secret.signature', '<html>forbidden</html>', 'KEY1234567', str_repeat('A', 45), ['reason' => 'secret']] as $unsafe) {
            $this->assertSame('APNsHTTP403:UnknownReason', ApnsFailureReason::code(403, $unsafe));
        }
    }

    public function test_normalized_provider_error_is_used_for_cache_invalidation_and_diagnostics(): void
    {
        Http::preventStrayRequests();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->once()->andReturn('provider-placeholder')
            ->shouldReceive('invalidate')->once();
        $token = str_repeat('a', 64);
        Http::fake(['https://api.sandbox.push.apple.com/3/device/'.$token => Http::response(['reason' => " InvalidProviderToken\n"], 403)]);
        $client = app(ApnsClient::class);
        $result = $client->send($token, 'development', 'test-delivery', 1);
        $this->assertSame('APNsHTTP403:InvalidProviderToken', $result['reason']);
        $this->assertSame('InvalidProviderToken', $client->diagnostics()['reason_code']);
        $this->assertSame(22, $client->diagnostics()['reason_length']);
        Http::assertSentCount(1);
    }
}
