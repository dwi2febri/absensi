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
        $this->withHeader('Idempotency-Key', 'out-only')->postJson('/api/v1/requests', $payload)
            ->assertUnprocessable()->assertJsonPath('error.code', 'CLOCK_IN_REQUIRED');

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
}
