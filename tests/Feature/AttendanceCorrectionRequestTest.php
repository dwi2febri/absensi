<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceCorrection;
use App\Services\RequestService;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttendanceCorrectionRequestTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function workday(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 19:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $shift = Shift::create(['name' => 'Jam kerja', 'start_time' => '08:00', 'end_time' => '17:00', 'grace_minutes' => 0]);
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-01']);
        $this->withToken($token);

        return [$admin, $employee];
    }

    public function test_absence_request_with_multiple_attachments_creates_a_session_only_after_approval(): void
    {
        Storage::fake('local');
        [$admin, $employee] = $this->workday();
        $payload = [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Lupa mencatat kehadiran.',
            'details' => ['proposed_check_in' => '2026-12-01T08:06:00+07:00', 'proposed_check_out' => '2026-12-01T17:00:00+07:00'],
            'attachments' => [UploadedFile::fake()->image('bukti.jpg'), UploadedFile::fake()->createWithContent('catatan.txt', 'Catatan tambahan.')],
        ];
        $result = $this->withHeader('Idempotency-Key', 'forgot-both')->postJson('/api/v1/requests', $payload)->assertOk()
            ->assertJsonCount(2, 'data.attachment_files')->assertJsonMissingPath('data.attachments')->json('data');
        $this->postJson('/api/v1/requests', $payload)->assertOk()->assertJsonPath('data.id', $result['id']);
        $this->assertDatabaseCount('employee_requests', 1);
        $this->assertDatabaseCount('attendance_sessions', 0);
        $url = '/api/v1/requests/'.$result['id'].'/attachment/1';
        $this->get($url)->assertDownload('catatan.txt');
        auth()->forgetGuards();
        $other = Employee::factory()->create();
        $this->withToken(User::findOrFail($other->user_id)->createToken('other')->plainTextToken)->get($url)->assertNotFound();
        auth()->forgetGuards();

        $this->actingAs($admin)->get('/admin/requests?request_type=koreksi')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.data.0.type', 'koreksi')->where('data.rows.data.0.attachment_files.1.name', 'catatan.txt'));
        $this->get('/admin/requests/'.$result['id'].'/attachment/0')->assertDownload('bukti.jpg');
        $this->post('/admin/requests/'.$result['id'].'/decision', ['decision' => 'approved'])->assertSessionHasNoErrors();
        $session = AttendanceSession::sole();
        $this->assertSame($employee->id, $session->employee_id);
        $this->assertEquals(6, $session->late_minutes);
        $this->assertSame('17:00', $session->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertDatabaseCount('attendance_events', 0);
    }

    public function test_clock_out_only_preserves_existing_clock_in_and_rejects_future_time(): void
    {
        [$admin, $employee] = $this->workday();
        $payload = ['type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Lupa Clock Out.',
            'details' => ['proposed_check_out' => '2026-12-01T16:45:00+07:00']];
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'hadir',
            'check_in_at' => '2026-12-01 00:57:00', 'employee_snapshot' => [],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0])]);
        $this->withHeader('Idempotency-Key', 'future-out')->postJson('/api/v1/requests', [...$payload, 'details' => ['proposed_check_out' => '2026-12-01T20:00:00+07:00']])
            ->assertUnprocessable()->assertJsonPath('error.code', 'FUTURE_CLOCK_TIME');
        $this->withHeader('Idempotency-Key', 'valid-out')->postJson('/api/v1/requests', $payload)->assertOk();
        $this->assertNull($session->fresh()->check_out_at);
        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.EmployeeRequest::sole()->id.'/decision', ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('07:57', $session->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertEquals(15, $session->fresh()->early_minutes);
    }

    public function test_recorded_late_clock_in_correction_requires_individual_approval(): void
    {
        [$admin, $employee] = $this->workday();
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'terlambat', 'late_minutes' => 15,
            'check_in_at' => '2026-12-01 01:15:00', 'check_out_at' => '2026-12-01 10:00:00', 'employee_snapshot' => [],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0]),
        ]);
        $id = $this->withHeader('Idempotency-Key', 'late-entry-adjustment')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Jam masuk perlu diperiksa.',
            'details' => ['adjust_recorded_clock' => 'in', 'proposed_check_in' => '2026-12-01T08:00:00+07:00'],
        ])->assertOk()->assertJsonPath('data.details.adjust_recorded_clock', 'in')->json('data.id');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-01 01:15:00']);
        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/approve-all', ['confirmed' => true, 'request_ids' => [$id]])
            ->assertSessionHas('warning');
        $this->assertDatabaseHas('employee_requests', ['id' => $id, 'status' => 'submitted']);
        $this->post('/admin/requests/'.$id.'/decision', ['decision' => 'approved'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $session->id, 'check_in_at' => '2026-12-01 01:00:00', 'check_out_at' => '2026-12-01 10:00:00',
            'status' => 'hadir', 'late_minutes' => 0,
        ]);
    }

    public function test_clock_out_correction_keeps_a_clock_in_during_the_start_minute_on_time(): void
    {
        [$admin, $employee] = $this->workday();
        Shift::query()->update(['start_time' => '07:45:00']);
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'terlambat', 'late_minutes' => 1,
            'check_in_at' => '2026-12-01 00:45:59', 'employee_snapshot' => [],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0]),
        ]);
        $this->withHeader('Idempotency-Key', 'on-time-entry-correction')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Lupa Clock Out.',
            'details' => ['proposed_check_out' => '2026-12-01T17:00:00+07:00'],
        ])->assertOk();
        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.EmployeeRequest::sole()->id.'/decision', ['decision' => 'approved'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-01 00:45:59', 'status' => 'hadir', 'late_minutes' => 0]);
    }

    public function test_clock_out_only_can_be_approved_without_inventing_a_clock_in(): void
    {
        [$admin, $employee] = $this->workday();
        $this->withHeader('Idempotency-Key', 'out-without-entry')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Hanya mencatat jam pulang.',
            'details' => ['proposed_check_out' => '2026-12-01T16:45:00+07:00'],
        ])->assertOk()->assertJsonPath('data.details.proposed_check_in', null);
        $this->assertDatabaseCount('attendance_sessions', 0);

        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.EmployeeRequest::sole()->id.'/decision', ['decision' => 'approved'])
            ->assertSessionHasNoErrors();

        $session = AttendanceSession::sole();
        $this->assertSame($employee->id, $session->employee_id);
        $this->assertNull($session->check_in_at);
        $this->assertSame('16:45', $session->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame(0, $session->late_minutes);
        $this->assertSame(15, $session->early_minutes);
        $this->get('/admin/attendance?from=2026-12-01&to=2026-12-01')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.check_out_source', 'request')
                ->where('data.rows.data.0.check_out_similarity_percent', null)->where('data.rows.data.0.check_in_source', null));
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-out.source', 'request')
            ->assertJsonPath('data.clocks.check-in.time', null)->assertJsonCount(0, 'data.events');
    }

    public function test_clock_in_only_creates_an_entry_without_an_exit_and_cannot_be_submitted_again(): void
    {
        [$admin, $employee] = $this->workday();
        $payload = [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Lupa Clock In.',
            'details' => ['proposed_check_in' => '2026-12-01T07:45:00+07:00'],
        ];
        $this->withHeader('Idempotency-Key', 'missing-times')->postJson('/api/v1/requests', [...$payload, 'details' => []])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CLOCK_TIME_REQUIRED');
        $this->withHeader('Idempotency-Key', 'entry-alone')->postJson('/api/v1/requests', $payload)->assertOk();

        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.EmployeeRequest::sole()->id.'/decision', ['decision' => 'approved'])
            ->assertSessionHasNoErrors();
        $session = AttendanceSession::sole();
        $this->assertSame('07:45', $session->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertNull($session->check_out_at);
        $this->assertSame(0, $session->late_minutes);

        auth()->forgetGuards();
        $token = User::findOrFail($employee->user_id)->createToken('again')->plainTextToken;
        $this->withToken($token)->withHeader('Idempotency-Key', 'entry-duplicate')->postJson('/api/v1/requests', $payload)
            ->assertStatus(409)->assertJsonPath('error.code', 'CLOCK_ALREADY_RECORDED');
        $this->assertDatabaseCount('employee_requests', 1);
    }

    public function test_clock_in_only_can_be_approved_and_preserves_an_existing_clock_out(): void
    {
        [$admin, $employee] = $this->workday();
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'hadir',
            'check_in_at' => null, 'check_out_at' => '2026-12-01 10:00:00', 'employee_snapshot' => [],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0]),
        ]);
        $payload = [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'reason' => 'Lupa Clock In.',
            'details' => ['proposed_check_in' => '2026-12-01T08:06:00+07:00'],
        ];
        $this->withHeader('Idempotency-Key', 'entry-only')->postJson('/api/v1/requests', $payload)->assertOk();

        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.EmployeeRequest::sole()->id.'/decision', ['decision' => 'approved'])
            ->assertSessionHasNoErrors();

        $this->assertSame('08:06', $session->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('17:00', $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame(6, $session->fresh()->late_minutes);
    }

    #[DataProvider('recordedClockProposals')]
    public function test_approval_replaces_recorded_clocks_with_proposals_and_preserves_camera_evidence(array $details, string $expectedEntry, string $expectedExit, string $entrySource, string $exitSource): void
    {
        [$admin, $employee] = $this->workday();
        $this->withHeader('Idempotency-Key', 'pending-before-camera')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01',
            'reason' => 'Jam kehadiran perlu diperbaiki.', 'details' => $details,
        ])->assertOk();
        $request = EmployeeRequest::sole();
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'terlambat',
            'check_in_at' => '2026-12-01 09:09:00', 'check_out_at' => '2026-12-01 09:10:00',
            'late_minutes' => 489, 'early_minutes' => 50,
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0]),
        ]);
        $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $events = [];
        foreach (['check-in' => $session->check_in_at, 'check-out' => $session->check_out_at] as $action => $time) {
            $event = AttendanceEvent::create([
                'attendance_session_id' => $session->id, 'attendance_location_id' => $location->id,
                'action' => $action, 'server_time' => $time, 'location_snapshot' => $location->toArray(),
                'latitude' => -7, 'longitude' => 110.4, 'accuracy_m' => 10, 'distance_m' => 5,
                'face_result' => ['similarity_percent' => 75], 'device_id' => 'test-phone',
            ]);
            $events[$event->id] = $event->fresh()->getRawOriginal();
        }
        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame($expectedEntry, $session->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame($expectedExit, $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame($entrySource === 'request' ? 0 : 489, $session->fresh()->late_minutes);
        $this->assertSame($exitSource === 'request' ? 0 : 50, $session->fresh()->early_minutes);
        foreach ($events as $id => $original) {
            $this->assertSame($original, AttendanceEvent::findOrFail($id)->getRawOriginal());
        }
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', $entrySource)
            ->assertJsonPath('data.clocks.check-out.source', $exitSource)->assertJsonCount(2, 'data.events');
        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $request->id, 'decision' => 'approved']);
    }

    public function test_replacing_a_recorded_clock_still_rejects_clock_in_after_clock_out(): void
    {
        [$admin, $employee] = $this->workday();
        $this->withHeader('Idempotency-Key', 'pending-invalid-order')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01',
            'reason' => 'Koreksi jam masuk.', 'details' => ['proposed_check_in' => '2026-12-01T17:30:00+07:00'],
        ])->assertOk();
        $request = EmployeeRequest::sole();
        $calendar = app(WorkCalendarService::class);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'terlambat',
            'check_in_at' => '2026-12-01 09:09:00', 'check_out_at' => '2026-12-01 09:10:00',
            'late_minutes' => 489, 'early_minutes' => 50, 'employee_snapshot' => [],
            'schedule_snapshot' => $calendar->snapshot($calendar->range($employee, '2026-12-01', '2026-12-01')[0]),
        ]);
        $before = $session->fresh()->getRawOriginal();
        auth()->forgetGuards();
        $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_CORRECTION');

        $this->assertSame('submitted', $request->fresh()->status);
        $this->assertSame($before, $session->fresh()->getRawOriginal());
        $this->assertDatabaseCount('approval_actions', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.correct', 'subject' => (string) $session->id]);
    }

    public static function recordedClockProposals(): array
    {
        return [
            'clock in only' => [['proposed_check_in' => '2026-12-01T07:25:00+07:00'], '07:25', '16:10', 'request', 'camera'],
            'clock out only' => [['proposed_check_out' => '2026-12-01T17:00:00+07:00'], '16:09', '17:00', 'camera', 'request'],
            'both clocks' => [[
                'proposed_check_in' => '2026-12-01T07:25:00+07:00',
                'proposed_check_out' => '2026-12-01T17:00:00+07:00',
            ], '07:25', '17:00', 'request', 'request'],
        ];
    }

    public function test_overnight_exit_request_can_replace_exit_that_matches_the_next_shift_entry(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $schedule = ['start' => '2026-12-21T00:00:00+07:00', 'end' => '2026-12-21T23:59:59+07:00', 'flexible' => true, 'overnight_checkout' => true];
        $session = AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-21', 'status' => 'hadir', 'check_in_at' => '2026-12-21 10:06:00', 'check_out_at' => '2026-12-22 09:24:00', 'schedule_snapshot' => $schedule, 'employee_snapshot' => []]);
        $request = EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id, 'type' => 'koreksi', 'status' => 'submitted', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'duration' => 1, 'reason' => 'Lupa Clock Out', 'details' => ['proposed_check_out' => '2026-12-22T07:50:00+07:00']]);
        $service = app(RequestService::class);
        $this->assertSame([$request->id], $service->bulkApprovalCandidates($admin, collect([$request])));
        $next = AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-22', 'status' => 'hadir', 'check_in_at' => '2026-12-22 09:24:47', 'schedule_snapshot' => $schedule, 'employee_snapshot' => []]);
        $prepared = app(AttendanceCorrection::class)->prepare($employee, '2026-12-21', $request->details);
        $this->assertNotEmpty($prepared['proposed_check_out']);
        $this->assertSame([$request->id], $service->bulkApprovalCandidates($admin, collect([$request])));
        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-12-22 07:50', $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('2026-12-22 16:24', $next->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertNull($next->fresh()->check_out_at);
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_checkout_dated_the_following_morning_approves_the_previous_overnight_session(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $previous = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-23', 'status' => 'hadir',
            'check_in_at' => '2026-12-23 10:28:00', 'employee_snapshot' => [],
            'schedule_snapshot' => ['start' => '2026-12-23T00:00:00+07:00', 'end' => '2026-12-23T23:59:59+07:00', 'flexible' => true, 'overnight_checkout' => true],
        ]);
        $current = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-24', 'status' => 'hadir',
            'check_in_at' => '2026-12-24 10:30:00', 'employee_snapshot' => [],
            'schedule_snapshot' => ['start' => '2026-12-24T00:00:00+07:00', 'end' => '2026-12-24T23:59:59+07:00', 'flexible' => true, 'overnight_checkout' => true],
        ]);
        $currentBefore = $current->fresh()->getRawOriginal();
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'koreksi', 'status' => 'submitted', 'start_date' => '2026-12-24', 'end_date' => '2026-12-24',
            'duration' => 1, 'reason' => 'Lupa Clock Out shift malam', 'details' => ['proposed_check_out' => '2026-12-24T08:42:00+07:00'],
        ]);

        $this->assertSame([$request->id], app(RequestService::class)->bulkApprovalCandidates($admin, collect([$request])));
        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $previous->id, 'check_in_at' => '2026-12-23 10:28:00', 'check_out_at' => '2026-12-24 01:42:00']);
        $this->assertSame($currentBefore, $current->fresh()->getRawOriginal());
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertDatabaseCount('attendance_sessions', 2);
    }

    public function test_new_morning_checkout_request_uses_a_legacy_satpam_shift_without_creating_another_session(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $previous = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-23', 'status' => 'hadir',
            'check_in_at' => '2026-12-23 10:28:00', 'employee_snapshot' => [],
            'schedule_snapshot' => ['start' => '2026-12-23T00:00:00+07:00', 'end' => '2026-12-23T23:59:59+07:00', 'flexible' => true],
        ]);
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;

        $id = $this->withToken($token)->withHeader('Idempotency-Key', 'overnight-morning-out')->postJson('/api/v1/requests', [
            'type' => 'koreksi', 'start_date' => '2026-12-24', 'end_date' => '2026-12-24', 'reason' => 'Lupa pulang dinas malam',
            'details' => ['proposed_check_out' => '2026-12-24T08:42:00+07:00'],
        ])->assertOk()->json('data.id');
        $this->assertNull($previous->fresh()->check_out_at);
        auth()->forgetGuards();
        $this->actingAs($admin)->post('/admin/requests/approve-all', ['confirmed' => true, 'request_ids' => [$id]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $previous->id, 'check_out_at' => '2026-12-24 01:42:00']);
        $this->assertDatabaseHas('employee_requests', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseCount('attendance_sessions', 1);
    }

    public static function ineligiblePreviousShifts(): array
    {
        return [
            'overnight disabled' => ['Satpam', false, '2026-12-23 10:28:00', null],
            'ordinary flexible position' => ['Sopir', null, '2026-12-23 10:28:00', null],
            'more than 24 hours' => ['Satpam', true, '2026-12-23 00:28:00', null],
            'different office' => ['Satpam', true, '2026-12-23 10:28:00', 99999],
        ];
    }

    public static function invalidOvernightExits(): array
    {
        return [
            'request dated checkout day' => ['2026-12-24', '2026-12-23 02:16:00'],
            'request dated shift day' => ['2026-12-23', '2026-12-23 02:16:00'],
            'recorded exit equals entry' => ['2026-12-24', '2026-12-23 07:38:00'],
        ];
    }

    #[DataProvider('invalidOvernightExits')]
    public function test_overnight_checkout_can_correct_a_recorded_exit_not_after_clock_in(string $requestDate, string $recordedExit): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $previous = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-23', 'status' => 'hadir',
            'check_in_at' => '2026-12-23 07:38:00', 'check_out_at' => $recordedExit, 'employee_snapshot' => [],
            'schedule_snapshot' => ['start' => '2026-12-23T00:00:00+07:00', 'end' => '2026-12-23T23:59:59+07:00', 'flexible' => true],
        ]);
        $current = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-24', 'status' => 'hadir',
            'check_in_at' => '2026-12-24 10:57:00', 'employee_snapshot' => [],
            'schedule_snapshot' => ['start' => '2026-12-24T00:00:00+07:00', 'end' => '2026-12-24T23:59:59+07:00', 'flexible' => true, 'overnight_checkout' => true],
        ]);
        $currentBefore = $current->fresh()->getRawOriginal();
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'koreksi', 'status' => 'submitted', 'start_date' => $requestDate, 'end_date' => $requestDate,
            'duration' => 1, 'reason' => 'Aplikasi Semar error', 'details' => ['proposed_check_out' => '2026-12-24T05:50:00+07:00'],
        ]);

        $this->assertSame([$request->id], app(RequestService::class)->bulkApprovalCandidates($admin, collect([$request])));
        $prepared = app(AttendanceCorrection::class)->prepare($employee, $requestDate, $request->details);
        $this->assertSame('2026-12-23T22:50:00+00:00', $prepared['proposed_check_out']);
        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $previous->id, 'check_in_at' => '2026-12-23 07:38:00', 'check_out_at' => '2026-12-23 22:50:00']);
        $this->assertSame($currentBefore, $current->fresh()->getRawOriginal());
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.correct', 'subject' => (string) $previous->id, 'changes->request_id' => $request->id]);
    }

    public static function protectedRecordedExits(): array
    {
        return [
            'valid recorded checkout' => ['Satpam', true, '2026-12-23 14:00:00', '2026-12-24T05:50:00+07:00', true],
            'overnight disabled' => ['Satpam', false, '2026-12-23 02:16:00', '2026-12-24T05:50:00+07:00', true],
            'ordinary flexible position' => ['Sopir', null, '2026-12-23 02:16:00', '2026-12-24T05:50:00+07:00', true],
            'more than 24 hours' => ['Satpam', true, '2026-12-23 02:16:00', '2026-12-24T15:00:00+07:00'],
        ];
    }

    #[DataProvider('protectedRecordedExits')]
    public function test_recorded_exit_submission_is_protected_but_approval_can_replace_it_with_a_valid_time(string $position, ?bool $overnight, string $recordedExit, string $proposedExit, bool $canApprove = false): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => $position]);
        $schedule = ['start' => '2026-12-23T00:00:00+07:00', 'end' => '2026-12-23T23:59:59+07:00', 'flexible' => true];
        if ($overnight !== null) {
            $schedule['overnight_checkout'] = $overnight;
        }
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-23', 'status' => 'hadir',
            'check_in_at' => '2026-12-23 07:38:00', 'check_out_at' => $recordedExit,
            'employee_snapshot' => [], 'schedule_snapshot' => $schedule,
        ]);
        $before = $session->fresh()->getRawOriginal();
        $this->withToken(User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken)
            ->withHeader('Idempotency-Key', 'recorded-exit-submission')->postJson('/api/v1/requests', [
                'type' => 'koreksi', 'start_date' => '2026-12-23', 'end_date' => '2026-12-23',
                'reason' => 'Koreksi Clock Out', 'details' => ['proposed_check_out' => $proposedExit],
            ])->assertConflict()->assertJsonPath('error.code', 'CLOCK_ALREADY_RECORDED');
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'koreksi', 'status' => 'submitted', 'start_date' => '2026-12-23', 'end_date' => '2026-12-23',
            'duration' => 1, 'reason' => 'Koreksi Clock Out', 'details' => ['proposed_check_out' => $proposedExit],
        ]);

        auth()->forgetGuards();
        $response = $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved']);
        if ($canApprove) {
            $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('2026-12-24 05:50', $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
            $this->assertSame('approved', $request->fresh()->status);
        } else {
            $response->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_CORRECTION');
            $this->assertSame($before, $session->fresh()->getRawOriginal());
            $this->assertSame('submitted', $request->fresh()->status);
        }
    }

    #[DataProvider('ineligiblePreviousShifts')]
    public function test_checkout_is_not_moved_to_an_ineligible_previous_shift(string $position, ?bool $overnight, string $entry, ?int $previousOffice): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => $position]);
        $schedule = ['start' => '2026-12-23T00:00:00+07:00', 'end' => '2026-12-23T23:59:59+07:00', 'flexible' => true];
        if ($overnight !== null) {
            $schedule['overnight_checkout'] = $overnight;
        }
        AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-23', 'status' => 'hadir',
            'check_in_at' => $entry, 'employee_snapshot' => ['office_id' => $previousOffice ?? $employee->office_id], 'schedule_snapshot' => $schedule,
        ]);
        AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-24', 'status' => 'hadir',
            'check_in_at' => '2026-12-24 10:30:00', 'employee_snapshot' => [],
            'schedule_snapshot' => [...$schedule, 'start' => '2026-12-24T00:00:00+07:00', 'end' => '2026-12-24T23:59:59+07:00'],
        ]);
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'koreksi', 'status' => 'submitted', 'start_date' => '2026-12-24', 'end_date' => '2026-12-24',
            'duration' => 1, 'reason' => 'Koreksi Clock Out', 'details' => ['proposed_check_out' => '2026-12-24T08:42:00+07:00'],
        ]);

        $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_CORRECTION');

        $this->assertSame('submitted', $request->fresh()->status);
        $this->assertDatabaseMissing('attendance_sessions', ['employee_id' => $employee->id, 'check_out_at' => '2026-12-24 01:42:00']);
    }
}
