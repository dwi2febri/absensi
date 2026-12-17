<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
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
}
