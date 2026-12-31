<?php

namespace Tests\Feature;

use App\Jobs\PublishActivityNotifications;
use App\Jobs\SendPushNotification;
use App\Models\Announcement;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\ActivityNotifications;
use App\Services\ApnsClient;
use App\Services\ApnsProviderToken;
use App\Services\NotificationBroadcasts;
use App\Services\PublishedPayslipNotifications;
use App\Services\PushDelivery;
use App\Services\RequestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ActivityNotificationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function processPublication(): void
    {
        $id = (int) DB::table('notification_broadcasts')->value('id');
        (new PublishActivityNotifications($id))->handle(app(NotificationBroadcasts::class));
    }

    public function test_office_announcements_are_queued_scoped_and_not_duplicated(): void
    {
        Queue::fake([PublishActivityNotifications::class, SendPushNotification::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $target = Employee::factory()->create();
        $outside = Employee::factory()->create();
        $inactive = Employee::factory()->create(['office_id' => $target->office_id, 'active' => false]);
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Pengumuman', 'body' => 'Informasi kantor', 'office_id' => $target->office_id])->assertRedirect()->assertSessionHasNoErrors();
        Queue::assertPushed(PublishActivityNotifications::class, 1);
        $this->assertDatabaseCount('notifications', 0);

        $this->processPublication();
        $this->processPublication();

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['user_id' => $target->user_id, 'event_type' => 'announcement.published']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $outside->user_id]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $inactive->user_id]);
        $this->assertDatabaseHas('notification_broadcasts', ['status' => 'completed']);
    }

    public function test_company_announcements_reach_active_employees_across_offices(): void
    {
        Queue::fake([PublishActivityNotifications::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $first = Employee::factory()->create();
        $second = Employee::factory()->create();
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Perusahaan', 'body' => 'Informasi umum'])->assertRedirect();
        $this->processPublication();
        $this->assertDatabaseHas('notifications', ['user_id' => $first->user_id, 'event_type' => 'announcement.published']);
        $this->assertDatabaseHas('notifications', ['user_id' => $second->user_id, 'event_type' => 'announcement.published']);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_personal_document_notifies_only_its_owner(): void
    {
        Queue::fake([PublishActivityNotifications::class]);
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $target = Employee::factory()->create();
        $other = Employee::factory()->create(['office_id' => $target->office_id]);
        $this->actingAs($admin)->post('/admin/documents', ['title' => 'Dokumen privat', 'employee_id' => $target->id, 'file' => UploadedFile::fake()->create('surat.pdf', 10, 'application/pdf')])->assertRedirect()->assertSessionHasNoErrors();
        $this->processPublication();
        $this->assertDatabaseHas('notifications', ['user_id' => $target->user_id, 'event_type' => 'document.published']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $other->user_id]);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_queue_outage_does_not_fail_publication_and_pending_publication_can_recover(): void
    {
        config(['services.apns.queue_connection' => 'sync']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Recovery', 'body' => 'Informasi'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('notification_broadcasts', ['status' => 'pending']);
        config(['services.apns.queue_connection' => 'database']);
        Queue::fake([PublishActivityNotifications::class]);
        app(NotificationBroadcasts::class)->dispatchPending();
        Queue::assertPushed(PublishActivityNotifications::class, 1);
        $this->processPublication();
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->user_id]);
    }

    public function test_announcement_push_uses_safe_event_title_and_stops_if_access_changes(): void
    {
        config(['services.apns.enabled' => true]);
        Queue::fake([PublishActivityNotifications::class, SendPushNotification::class]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'iphone', 'name' => 'iPhone', 'platform' => 'ios']);
        $user = User::findOrFail($employee->user_id);
        $this->withToken($user->createToken('iOS')->plainTextToken)->postJson('/api/v1/devices/push-token', ['device_id' => 'iphone', 'token' => str_repeat('a', 64), 'environment' => 'development'])->assertOk();
        $announcement = Announcement::create(['title' => 'Confidential title', 'body' => 'Secret content', 'office_id' => $employee->office_id, 'created_by' => $admin->id]);
        app(NotificationBroadcasts::class)->publish('announcement', $announcement->id);
        $this->processPublication();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->once()->andReturn('provider-placeholder');
        Http::fake(['https://api.sandbox.push.apple.com/3/device/'.str_repeat('a', 64) => Http::response([], 200)]);
        $deliveryId = (int) DB::table('push_deliveries')->value('id');
        (new SendPushNotification($deliveryId))->handle(app(ApnsClient::class));
        Http::assertSent(fn ($request) => $request['aps']['alert']['title'] === 'Pengumuman baru'
            && $request['event_type'] === 'announcement.published'
            && ! str_contains(json_encode($request->data()), 'Confidential') && ! str_contains(json_encode($request->data()), 'Secret'));
        DB::table('push_deliveries')->where('id', $deliveryId)->update(['sent_at' => null, 'status' => 'pending']);
        $employee->update(['office_id' => Employee::factory()->create()->office_id]);
        (new SendPushNotification($deliveryId))->handle(app(ApnsClient::class));
        Http::assertSentCount(1);
        $this->assertDatabaseHas('push_deliveries', ['id' => $deliveryId, 'status' => 'cancelled']);
    }

    public function test_deleted_announcement_is_not_distributed(): void
    {
        Queue::fake([PublishActivityNotifications::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->create();
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Dihapus', 'body' => 'Informasi'])->assertRedirect();
        DB::table('announcements')->delete();
        $this->processPublication();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseHas('notification_broadcasts', ['status' => 'cancelled']);
    }

    public function test_new_payslips_are_notified_once_without_sending_historical_or_unpublished_slips(): void
    {
        $this->freezeTime();
        $employee = Employee::factory()->create();
        DB::table('application_settings')->where('key', 'activity_notifications_started_at')->update(['value' => json_encode(now()->subMinute()->toIso8601String(), JSON_THROW_ON_ERROR)]);
        foreach (['2027-01' => now(), '2026-12' => now()->subDay(), '2027-02' => null] as $period => $published) {
            DB::table('payslips')->insert(['employee_id' => $employee->id, 'period' => $period, 'earnings' => '{}', 'deductions' => '{}', 'gross_pay' => 100, 'deduction_total' => 0, 'net_pay' => 100, 'published_at' => $published, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(PublishedPayslipNotifications::class)->publish();
        app(PublishedPayslipNotifications::class)->publish();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->user_id, 'event_type' => 'payslip.published']);
    }

    public function test_notification_and_push_are_rolled_back_together(): void
    {
        config(['services.apns.enabled' => true]);
        Queue::fake([SendPushNotification::class]);
        $employee = Employee::factory()->create();
        try {
            DB::transaction(function () use ($employee): void {
                app(ActivityNotifications::class)->send($employee->user_id, 'request.approved', 'Keputusan', 'Disetujui');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_decisions_and_cancellation_create_typed_notifications(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        foreach (['approved', 'rejected', 'cancelled'] as $decision) {
            $request = EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id, 'type' => 'izin', 'status' => 'submitted', 'start_date' => '2027-01-04', 'end_date' => '2027-01-04', 'duration' => 1, 'reason' => 'Uji', 'details' => []]);
            if ($decision === 'cancelled') {
                $user = User::findOrFail($employee->user_id);
                $this->withToken($user->createToken('mobile')->plainTextToken)->postJson('/api/v1/requests/'.$request->id.'/cancel')->assertOk();
            } else {
                app(RequestService::class)->decide($admin, $request, $decision, null);
            }
            $this->assertDatabaseHas('notifications', ['user_id' => $employee->user_id, 'event_type' => 'request.'.$decision, 'subject_id' => $request->id]);
        }
    }

    public function test_apns_uses_the_correct_environment_and_event_specific_titles(): void
    {
        Http::preventStrayRequests();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->twice()->andReturn('provider-placeholder');
        $token = str_repeat('a', 64);
        Http::fake([
            'https://api.sandbox.push.apple.com/3/device/'.$token => Http::response([], 200),
            'https://api.push.apple.com/3/device/'.$token => Http::response([], 200),
        ]);
        foreach (['development' => 'request.approved', 'production' => 'document.published'] as $environment => $event) {
            $result = app(ApnsClient::class)->send($token, $environment, 'c8d7d39f-fc97-4b63-ac5c-3c3e4fec7373', 1, $event);
            $this->assertTrue($result['sent']);
        }
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['event_type'] === 'request.approved' && $request['aps']['alert']['title'] === 'Pengajuan disetujui');
        Http::assertSent(fn ($request) => $request['event_type'] === 'document.published' && $request['aps']['alert']['title'] === 'Dokumen baru');
    }

    public function test_new_devices_notify_existing_sessions_once(): void
    {
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'old-phone', 'name' => 'Lama', 'platform' => 'ios']);
        $this->assertDatabaseCount('notifications', 0);
        EmployeeDevice::register($employee, ['device_id' => 'new-phone', 'name' => 'Baru', 'platform' => 'ios']);
        EmployeeDevice::register($employee, ['device_id' => 'new-phone', 'name' => 'Baru', 'platform' => 'ios']);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->user_id, 'event_type' => 'security.device_registered']);
    }

    public function test_missing_push_preparation_recovers_without_duplicate_inbox_entries(): void
    {
        config(['services.apns.enabled' => true]);
        $employee = Employee::factory()->create();
        $this->partialMock(PushDelivery::class)->shouldReceive('schedule')->once()->andReturnNull();
        $id = app(ActivityNotifications::class)->send($employee->user_id, 'request.approved', 'Keputusan', 'Disetujui', eventKey: 'recovery-test');
        $this->assertDatabaseHas('notifications', ['id' => $id, 'push_prepared_at' => null]);
        app()->forgetInstance(PushDelivery::class);
        Queue::fake([SendPushNotification::class]);
        app(PushDelivery::class)->dispatchPending();
        $this->assertNotNull(DB::table('notifications')->where('id', $id)->value('push_prepared_at'));
        $this->assertSame($id, app(ActivityNotifications::class)->send($employee->user_id, 'request.approved', 'Keputusan', 'Disetujui', eventKey: 'recovery-test'));
        $this->assertDatabaseCount('notifications', 1);
        Queue::assertNothingPushed();
    }

    public function test_database_worker_processes_publication_and_apns_delivery_end_to_end(): void
    {
        config(['services.apns.enabled' => true, 'services.apns.queue_connection' => 'database']);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        EmployeeDevice::register($employee, ['device_id' => 'iphone-worker', 'name' => 'iPhone', 'platform' => 'ios']);
        $user = User::findOrFail($employee->user_id);
        $this->withToken($user->createToken('iOS')->plainTextToken)->postJson('/api/v1/devices/push-token', ['device_id' => 'iphone-worker', 'token' => str_repeat('b', 64), 'environment' => 'production'])->assertOk();
        $this->mock(ApnsProviderToken::class)->shouldReceive('token')->once()->andReturn('provider-placeholder');
        Http::fake(['https://api.push.apple.com/3/device/'.str_repeat('b', 64) => Http::response([], 200)]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Uji worker', 'body' => 'Informasi', 'office_id' => $employee->office_id])->assertRedirect();
        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'push', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--max-jobs' => 5])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseHas('notification_broadcasts', ['status' => 'completed']);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'event_type' => 'announcement.published']);
        $this->assertDatabaseHas('push_deliveries', ['status' => 'sent']);
        Http::assertSentCount(1);
    }
}
