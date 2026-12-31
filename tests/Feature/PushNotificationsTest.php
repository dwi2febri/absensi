<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\ApnsClient;
use App\Services\ApnsProviderToken;
use App\Services\PushDelivery;
use App\Services\RequestService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class PushNotificationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.apns.enabled' => true]);
    }

    /** @return array{0: Employee, 1: string} */
    private function device(string $device = 'test-iphone'): array
    {
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => $device, 'name' => 'iPhone', 'platform' => 'ios']);

        return [$employee, User::findOrFail($employee->user_id)->createToken('iPhone', ['*'], now()->addDay())->plainTextToken];
    }

    /** @return array{device_id: string, token: string, environment: string} */
    private function payload(string $device = 'test-iphone', string $digit = 'a'): array
    {
        return ['device_id' => $device, 'token' => str_repeat($digit, 64), 'environment' => 'development'];
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_queue_failure_does_not_fail_request_decisions_and_leaves_delivery_pending(): void
    {
        [$employee, $token] = $this->device();
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk();
        $actor = User::factory()->create(['role' => 'super_admin']);
        $request = EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id,
            'approver_id' => $actor->id, 'type' => 'izin', 'status' => 'submitted', 'start_date' => '2026-12-31',
            'end_date' => '2026-12-31', 'reason' => 'Test', 'duration' => 1, 'details' => []]);
        $this->partialMock(PushDelivery::class)->shouldReceive('dispatchPending')->once()->andThrow(new RuntimeException('Queue offline'));

        app(RequestService::class)->decide($actor, $request, 'rejected', 'Test decision');

        $this->assertDatabaseHas('employee_requests', ['id' => $request->id, 'status' => 'rejected']);
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->user_id, 'title' => 'Keputusan pengajuan']);
        $this->assertDatabaseHas('push_deliveries', ['status' => 'pending']);
    }

    public function test_push_enqueue_failure_cannot_rollback_a_successful_decision(): void
    {
        [$employee] = $this->device();
        $actor = User::factory()->create(['role' => 'super_admin']);
        $request = EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id,
            'approver_id' => $actor->id, 'type' => 'izin', 'status' => 'submitted', 'start_date' => '2026-12-31',
            'end_date' => '2026-12-31', 'reason' => 'Test', 'duration' => 1, 'details' => []]);
        $this->partialMock(PushDelivery::class)->shouldReceive('enqueue')->once()->andThrow(new RuntimeException('Push storage offline'));

        app(RequestService::class)->decide($actor, $request, 'rejected', null);

        $this->assertDatabaseHas('employee_requests', ['id' => $request->id, 'status' => 'rejected']);
        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $request->id, 'decision' => 'rejected']);
    }

    public function test_rolled_back_transactions_do_not_schedule_push(): void
    {
        Queue::fake([SendPushNotification::class]);
        try {
            DB::transaction(function (): void {
                app(PushDelivery::class)->schedule(999);
                throw new RuntimeException('Primary transaction rolled back');
            });
        } catch (RuntimeException) {
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('push_deliveries', 0);
    }

    public function test_provider_signs_with_library_allows_private_storage_and_rejects_public_paths(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $private);
        $path = tempnam(sys_get_temp_dir(), 'semar-apns-test-');
        file_put_contents($path, $private);
        try {
            config(['services.apns.key_path' => $path, 'services.apns.key_id' => 'TESTKEY123', 'services.apns.team_id' => 'TESTTEAM12']);
            $provider = app(ApnsProviderToken::class);
            $token = $provider->token();
            $claims = JWT::decode($token, new Key(openssl_pkey_get_details($key)['key'], 'ES256'));
            $this->assertSame('TESTTEAM12', $claims->iss);
            $this->assertSame($token, $provider->token());
        } finally {
            unlink($path);
        }
        $directory = storage_path('app/private/apns');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $privatePath = tempnam($directory, 'test-key-');
        file_put_contents($privatePath, $private);
        try {
            config(['services.apns.key_path' => $privatePath]);
            $claims = JWT::decode(app(ApnsProviderToken::class)->token(), new Key(openssl_pkey_get_details($key)['key'], 'ES256'));
            $this->assertSame('TESTTEAM12', $claims->iss);
        } finally {
            unlink($privatePath);
        }
        config(['services.apns.key_path' => public_path('index.php')]);
        $this->expectException(RuntimeException::class);
        app(ApnsProviderToken::class)->token();
    }

    public function test_provider_rejects_a_private_symlink_into_public(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows requires additional privileges to create file symlinks.');
        }
        $directory = storage_path('app/private/apns');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        config(['services.apns.key_id' => 'TESTKEY123', 'services.apns.team_id' => 'TESTTEAM12']);
        $link = $directory.'/test-link-'.bin2hex(random_bytes(6));
        symlink(public_path('index.php'), $link);
        try {
            config(['services.apns.key_path' => $link]);
            app(ApnsProviderToken::class)->token();
            $this->fail('Private storage must not permit a symlink into public.');
        } catch (RuntimeException $exception) {
            $this->assertSame('APNs authentication is not configured.', $exception->getMessage());
        } finally {
            unlink($link);
        }
    }

    public function test_push_rejects_a_discarding_or_synchronous_queue(): void
    {
        foreach (['sync', 'deferred', 'background', 'null'] as $driver) {
            config(['services.apns.queue_connection' => 'push-test', 'queue.connections.push-test.driver' => $driver]);
            try {
                app(PushDelivery::class)->dispatchPending();
                $this->fail('Push must use a durable asynchronous queue.');
            } catch (RuntimeException $exception) {
                $this->assertSame('APNs requires an asynchronous queue connection.', $exception->getMessage());
            }
        }
    }

    public function test_registration_requires_authentication_and_a_registered_ios_device(): void
    {
        $this->postJson('/api/v1/devices/push-token', $this->payload())->assertUnauthorized();
        [$employee, $token] = $this->device();

        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload('another-device'))->assertForbidden();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_registration_validates_token_and_environment_without_storing_invalid_data(): void
    {
        [$employee, $token] = $this->device();

        $this->bearer($token)->postJson('/api/v1/devices/push-token', [])->assertUnprocessable()->assertJsonValidationErrors(['device_id', 'token', 'environment']);
        $this->bearer($token)->postJson('/api/v1/devices/push-token', [...$this->payload(), 'token' => 'not-a-token', 'environment' => 'arbitrary'])->assertUnprocessable()->assertJsonValidationErrors(['token', 'environment']);
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_registration_encrypts_tokens_and_rotates_without_duplicates(): void
    {
        [$employee, $token] = $this->device();

        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk()->assertExactJson(['data' => ['registered' => true]]);
        $stored = DB::table('push_tokens')->first();
        $this->assertSame(str_repeat('a', 64), Crypt::decryptString($stored->token_encrypted));
        $this->assertNotSame(str_repeat('a', 64), $stored->token_encrypted);
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk();
        $this->assertDatabaseCount('push_tokens', 1);
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload(digit: 'b'))->assertOk();
        $this->assertDatabaseCount('push_tokens', 1);
        $this->assertDatabaseHas('push_tokens', ['user_id' => $employee->user_id, 'token_hash' => hash('sha256', str_repeat('b', 64))]);
    }

    public function test_delete_and_logout_cannot_leave_bindings_or_remove_another_users_binding(): void
    {
        [$first, $firstToken] = $this->device('first-phone');
        [$second, $secondToken] = $this->device('second-phone');
        $this->bearer($firstToken)->postJson('/api/v1/devices/push-token', $this->payload('first-phone'))->assertOk();
        $this->bearer($secondToken)->postJson('/api/v1/devices/push-token', $this->payload('second-phone', 'b'))->assertOk();

        $this->bearer($firstToken)->deleteJson('/api/v1/devices/push-token', ['device_id' => 'second-phone'])->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 2);
        $this->bearer($firstToken)->deleteJson('/api/v1/devices/push-token', ['device_id' => 'first-phone'])->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 1);
        $this->bearer($secondToken)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_rebinding_a_shared_device_token_cancels_the_old_accounts_queued_push(): void
    {
        Http::preventStrayRequests();
        [$first, $firstToken] = $this->device('first-phone');
        [$second, $secondToken] = $this->device('second-phone');
        $this->bearer($firstToken)->postJson('/api/v1/devices/push-token', $this->payload('first-phone'))->assertOk();
        $notificationId = DB::table('notifications')->insertGetId(['user_id' => $first->user_id, 'title' => 'Test', 'body' => 'Private', 'created_at' => now(), 'updated_at' => now()]);
        app(PushDelivery::class)->enqueue($notificationId);
        $deliveryId = DB::table('push_deliveries')->value('id');

        $this->bearer($secondToken)->postJson('/api/v1/devices/push-token', $this->payload('second-phone'))->assertOk();
        (new SendPushNotification($deliveryId))->handle(app(ApnsClient::class));

        Http::assertNothingSent();
        $this->assertDatabaseCount('push_tokens', 1);
        $this->assertDatabaseHas('push_tokens', ['user_id' => $second->user_id]);
        $this->assertDatabaseHas('push_deliveries', ['id' => $deliveryId, 'status' => 'cancelled']);
        config(['services.apns.enabled' => false]);
        $this->bearer($secondToken)->deleteJson('/api/v1/devices/push-token', ['device_id' => 'second-phone'])->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_disabled_feature_preserves_inbox_without_sending_push(): void
    {
        [$employee, $token] = $this->device();
        config(['services.apns.enabled' => false]);
        Queue::fake([SendPushNotification::class]);

        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertServiceUnavailable();
        $id = DB::table('notifications')->insertGetId(['user_id' => $employee->user_id, 'title' => 'Test', 'body' => 'Message', 'created_at' => now(), 'updated_at' => now()]);
        app(PushDelivery::class)->enqueue($id);
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('notifications', ['id' => $id]);
    }

    public function test_delivery_is_queued_once_and_rechecking_a_sent_job_does_not_send_again(): void
    {
        Http::preventStrayRequests();
        [$employee, $token] = $this->device();
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk();
        $id = DB::table('notifications')->insertGetId(['user_id' => $employee->user_id, 'title' => 'Private title', 'body' => 'Sensitive medical text', 'created_at' => now(), 'updated_at' => now()]);
        Queue::fake([SendPushNotification::class]);
        app(PushDelivery::class)->enqueue($id);
        app(PushDelivery::class)->enqueue($id);
        app(PushDelivery::class)->dispatchPending();
        Queue::assertPushed(SendPushNotification::class, 1);
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->once()->andReturn('test-provider-token');
        Http::fake(['https://api.sandbox.push.apple.com/3/device/'.str_repeat('a', 64) => Http::response([], 200)]);
        $job = new SendPushNotification(DB::table('push_deliveries')->value('id'));

        $job->handle(app(ApnsClient::class));
        $job->handle(app(ApnsClient::class));

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['notification_id'] === (string) $id
            && ! str_contains(json_encode($request->data()), 'Sensitive medical text')
            && $request->hasHeader('apns-topic', 'co.id.bkkjateng.semar.ios'));
        $this->assertDatabaseHas('push_deliveries', ['notification_id' => $id, 'status' => 'sent']);
    }

    public function test_revoked_device_prevents_a_queued_notification_from_being_sent(): void
    {
        Http::preventStrayRequests();
        [$employee, $token] = $this->device();
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk();
        $id = DB::table('notifications')->insertGetId(['user_id' => $employee->user_id, 'title' => 'Test', 'body' => 'Message', 'created_at' => now(), 'updated_at' => now()]);
        Queue::fake([SendPushNotification::class]);
        app(PushDelivery::class)->enqueue($id);
        EmployeeDevice::where('employee_id', $employee->id)->update(['active' => false]);

        (new SendPushNotification(DB::table('push_deliveries')->value('id')))->handle(app(ApnsClient::class));

        Http::assertNothingSent();
        $this->assertDatabaseHas('push_deliveries', ['notification_id' => $id, 'status' => 'cancelled']);
    }

    public function test_apns_invalid_token_is_removed_and_transient_errors_remain_retryable(): void
    {
        Http::preventStrayRequests();
        [$employee, $token] = $this->device();
        $this->bearer($token)->postJson('/api/v1/devices/push-token', $this->payload())->assertOk();
        $id = DB::table('notifications')->insertGetId(['user_id' => $employee->user_id, 'title' => 'Test', 'body' => 'Message', 'created_at' => now(), 'updated_at' => now()]);
        Queue::fake([SendPushNotification::class]);
        app(PushDelivery::class)->enqueue($id);
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->twice()->andReturn('test-provider-token');
        $url = 'https://api.sandbox.push.apple.com/3/device/'.str_repeat('a', 64);
        Http::fake([$url => Http::sequence()->push(['reason' => 'TooManyRequests'], 429)->push(['reason' => 'Unregistered'], 410)]);
        $job = new SendPushNotification(DB::table('push_deliveries')->value('id'));
        try {
            $job->handle(app(ApnsClient::class));
            $this->fail('Transient APNs failures must remain retryable.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 429', $exception->getMessage());
        }
        $this->assertDatabaseHas('push_deliveries', ['notification_id' => $id, 'status' => 'pending']);
        $job->handle(app(ApnsClient::class));
        $this->assertDatabaseCount('push_tokens', 0);
    }
}
