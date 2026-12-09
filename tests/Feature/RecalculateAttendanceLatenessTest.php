<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RecalculateAttendanceLatenessTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attendance(string $clockIn = '2026-12-09 00:45:59'): AttendanceSession
    {
        return AttendanceSession::create([
            'employee_id' => Employee::factory()->create()->id, 'work_date' => '2026-12-09',
            'check_in_at' => $clockIn, 'check_out_at' => '2026-12-09 09:00:00',
            'status' => 'terlambat', 'late_minutes' => 1, 'early_minutes' => 0,
            'schedule_snapshot' => ['start' => '2026-12-09T07:45:00+07:00', 'end' => '2026-12-09T16:00:00+07:00', 'grace_minutes' => 0],
            'employee_snapshot' => [],
        ]);
    }

    public function test_preview_does_not_write_and_apply_repairs_only_the_selected_date_without_changing_clock_times(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00', 'Asia/Jakarta'));
        $onTime = $this->attendance();
        $late = $this->attendance('2026-12-09 00:46:59');
        $late->update(['late_minutes' => 2]);
        $otherDate = $this->attendance();
        $otherDate->update(['work_date' => '2026-12-08']);

        $this->artisan('attendance:recalculate-lateness')->expectsOutput('Pratinjau perubahan: 2 catatan (2026-12-09 s.d. 2026-12-09).')->assertSuccessful();
        $this->assertSame('terlambat', $onTime->fresh()->status);
        $this->assertSame(2, $late->fresh()->late_minutes);

        $this->artisan('attendance:recalculate-lateness', ['--from' => '2026-12-09', '--to' => '2026-12-09', '--apply' => true])
            ->expectsOutput('Diperbarui: 2 catatan (2026-12-09 s.d. 2026-12-09).')->assertSuccessful();
        $this->assertDatabaseHas('attendance_sessions', ['id' => $onTime->id, 'status' => 'hadir', 'late_minutes' => 0, 'check_in_at' => '2026-12-09 00:45:59', 'check_out_at' => '2026-12-09 09:00:00', 'early_minutes' => 0]);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $late->id, 'status' => 'terlambat', 'late_minutes' => 1, 'check_in_at' => '2026-12-09 00:46:59']);
        $this->assertSame('terlambat', $otherDate->fresh()->status);
        $this->artisan('attendance:recalculate-lateness', ['--apply' => true])
            ->expectsOutput('Diperbarui: 0 catatan (2026-12-09 s.d. 2026-12-09).')->assertSuccessful();
    }

    public function test_missing_schedule_and_special_status_are_not_rewritten(): void
    {
        $noSchedule = $this->attendance();
        $noSchedule->update(['schedule_snapshot' => []]);
        $invalidSchedule = $this->attendance();
        $invalidSchedule->update(['schedule_snapshot' => ['start' => 'invalid-date']]);
        $specialStatus = $this->attendance();
        $specialStatus->update(['status' => 'cuti']);

        $this->artisan('attendance:recalculate-lateness', ['--from' => '2026-12-09', '--apply' => true])->assertSuccessful();
        $this->assertSame('terlambat', $noSchedule->fresh()->status);
        $this->assertSame('terlambat', $invalidSchedule->fresh()->status);
        $this->assertSame('cuti', $specialStatus->fresh()->status);
    }

    public function test_invalid_or_reversed_dates_are_rejected_without_writing(): void
    {
        $session = $this->attendance();
        $this->artisan('attendance:recalculate-lateness', ['--from' => 'invalid-date', '--apply' => true])->assertExitCode(2);
        $this->artisan('attendance:recalculate-lateness', ['--from' => '2026-12-10', '--to' => '2026-12-09', '--apply' => true])->assertExitCode(2);

        $this->assertSame('terlambat', $session->fresh()->status);
    }
}
