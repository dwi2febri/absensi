<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\FcmStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FcmStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function token(string $provider): int
    {
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => $provider.'-device', 'platform' => $provider === 'fcm' ? 'android' : 'ios', 'name' => 'Test']);
        $user = User::findOrFail($employee->user_id);
        $access = $user->createToken('Test');

        return DB::table('push_tokens')->insertGetId(['user_id' => $user->id, 'personal_access_token_id' => $access->accessToken->id,
            'device_id' => $provider.'-device', 'provider' => $provider, 'environment' => $provider === 'fcm' ? 'android' : 'production',
            'token_hash' => hash('sha256', $provider), 'token_encrypted' => 'DO_NOT_PRINT_DEVICE_TOKEN', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function delivery(int $token, string $status, ?string $reason = null): int
    {
        $userId = DB::table('push_tokens')->where('id', $token)->value('user_id');
        $notification = DB::table('notifications')->insertGetId(['user_id' => $userId, 'title' => 'DO_NOT_PRINT_NOTIFICATION', 'body' => 'DO_NOT_PRINT_BODY', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('push_deliveries')->insertGetId(['uuid' => (string) Str::uuid(), 'notification_id' => $notification,
            'push_token_id' => $token, 'token_hash' => 'DO_NOT_PRINT_HASH', 'status' => $status, 'failure_reason' => $reason,
            'created_at' => '2026-12-31 17:59:59', 'updated_at' => '2026-12-31 18:00:01', 'sent_at' => $status === 'sent' ? '2026-12-31 18:00:01' : null]);
    }

    public function test_global_admin_gets_android_only_counts_latest_deliveries_and_wib_without_sending_push_or_exposing_secrets(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake();
        $path = tempnam(sys_get_temp_dir(), 'fcm-status-test-');
        file_put_contents($path, json_encode(['type' => 'service_account', 'project_id' => 'semar-push', 'client_email' => 'DO_NOT_PRINT_EMAIL@example.com', 'private_key' => 'DO_NOT_PRINT_PRIVATE_KEY']));
        config(['services.fcm.enabled' => true, 'services.fcm.project_id' => 'semar-push', 'services.fcm.credentials_path' => $path]);
        try {
            $android = $this->token('fcm');
            for ($index = 0; $index < 24; $index++) {
                $this->delivery($android, 'sent');
            }
            $failed = $this->delivery($android, 'failed', 'FCMHTTP403');
            $this->delivery($android, 'processing');
            $latest = $this->delivery($android, 'pending');
            $ios = $this->delivery($this->token('apns'), 'sent');
            $admin = User::factory()->create(['role' => 'super_admin']);
            $response = $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('data.fcmStatus.enabled', true)->where('data.fcmStatus.tables_ready', true)
                ->where('data.fcmStatus.key_readable', true)->where('data.fcmStatus.credentials_set', true)
                ->where('data.fcmStatus.project_id', 'semar-push')->where('data.fcmStatus.devices', 1)
                ->where('data.fcmStatus.counts.sent', 24)->where('data.fcmStatus.counts.failed', 1)
                ->where('data.fcmStatus.counts.processing', 1)->where('data.fcmStatus.counts.pending', 1)
                ->has('data.fcmStatus.recent', 25)->where('data.fcmStatus.recent.0.id', $latest)
                ->where('data.fcmStatus.recent.0.created_at', '2027-01-01 00:59:59')->where('data.fcmStatus.recent.0.sent_at', null)
                ->where('data.fcmStatus.recent.2.id', $failed)->where('data.fcmStatus.recent.2.failure_reason', 'FCMHTTP403')
                ->where('data.fcmStatus.recent.3.sent_at', '2027-01-01 01:00:01')
                ->where('data.apnsStatus.devices', 1)->where('data.apnsStatus.counts.sent', 1)->where('data.apnsStatus.recent.0.id', $ios));
            $this->assertStringNotContainsString('DO_NOT_PRINT', $response->getContent());
            $this->assertStringNotContainsString($path, $response->getContent());
            $this->assertDatabaseHas('push_deliveries', ['id' => $latest, 'status' => 'pending', 'created_at' => '2026-12-31 17:59:59']);
            Http::assertNothingSent();
            Queue::assertNothingPushed();
        } finally {
            unlink($path);
        }
    }

    public function test_scoped_admin_and_unauthenticated_visitors_cannot_read_global_fcm_monitoring(): void
    {
        $this->get('/admin/settings')->assertRedirect('/login');
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.fcmStatus', null));
    }

    public function test_missing_or_invalid_service_account_is_reported_without_leaking_its_content(): void
    {
        config(['services.fcm.enabled' => false, 'services.fcm.credentials_path' => '/missing-private-firebase-file.json']);
        $status = app(FcmStatus::class)->summary();
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['key_readable']);
        $this->assertFalse($status['credentials_set']);
        $path = tempnam(sys_get_temp_dir(), 'fcm-status-test-');
        config(['services.fcm.credentials_path' => $path, 'services.fcm.project_id' => 'semar-push']);
        try {
            file_put_contents($path, 'INVALID_JSON_SECRET');
            $status = app(FcmStatus::class)->summary();
            $this->assertTrue($status['key_readable']);
            $this->assertFalse($status['credentials_set']);
            file_put_contents($path, json_encode(['type' => 'service_account', 'project_id' => 'wrong-project', 'private_key' => 'secret', 'client_email' => 'test@example.com']));
            $this->assertFalse(app(FcmStatus::class)->summary()['credentials_set']);
            config(['services.fcm.credentials_path' => public_path('index.php')]);
            $this->assertFalse(app(FcmStatus::class)->summary()['key_readable']);
        } finally {
            unlink($path);
        }
    }

    public function test_failure_details_only_include_safe_known_codes_and_missing_schema_is_reported(): void
    {
        $android = $this->token('fcm');
        $this->delivery($android, 'failed', 'SECRET_FROM_TRANSPORT');
        $this->delivery($android, 'failed', 'FCM:SENDER_ID_MISMATCH');
        $this->delivery($android, 'failed');
        $status = app(FcmStatus::class)->summary();
        $this->assertSame('FCM:UnknownFailure', $status['recent'][0]['failure_reason']);
        $this->assertNotEmpty($status['recent'][0]['failure_hint']);
        $this->assertSame('FCM:SENDER_ID_MISMATCH', $status['recent'][1]['failure_reason']);
        $this->assertSame('FCM:UnknownFailure', $status['recent'][2]['failure_reason']);
        $this->assertStringNotContainsString('SECRET_FROM_TRANSPORT', json_encode($status));
        Schema::drop('push_deliveries');
        $status = app(FcmStatus::class)->summary();
        $this->assertFalse($status['tables_ready']);
        $this->assertSame([], $status['recent']);
    }
}
