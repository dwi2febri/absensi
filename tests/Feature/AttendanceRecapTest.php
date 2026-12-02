<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Services\ReportService;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceRecapTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_recap_counts_scoped_employee_days_and_approved_workday_leave(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create(['type' => 'KP', 'branch_id' => null]);
        $staff = Employee::factory()->count(5)->create(['office_id' => $office->id]);
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        DB::table('holidays')->insert(['date' => '2026-12-01', 'name' => 'Libur uji']);
        foreach ([[$staff[1], true], [$staff[2], false]] as [$employee, $complete]) {
            AttendanceSession::create([
                'employee_id' => $employee->id, 'work_date' => '2026-11-30', 'status' => $complete ? 'terlambat' : 'hadir',
                'check_in_at' => now(), 'check_out_at' => $complete ? now()->addHours(7) : null,
                'late_minutes' => $complete ? 10 : 0, 'early_minutes' => $complete ? 20 : 0,
                'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id],
            ]);
        }
        foreach ([[$staff[3], 'sakit', 'approved', '2026-11-30'], [$staff[4], 'cuti', 'approved', '2026-12-03'], [$staff[4], 'cuti', 'approved', '2026-12-03'], [$staff[0], 'sakit', 'submitted', '2026-11-30']] as [$employee, $type, $status, $end]) {
            EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
                'type' => $type, 'status' => $status, 'start_date' => '2026-11-30', 'end_date' => $end, 'reason' => 'Keperluan pegawai']);
        }
        Employee::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $this->actingAs($admin)->get('/admin/attendance?view=recap&status=alpha&from=2026-11-30&to=2026-12-03&branch_id=-'.$office->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows', null)->where('data.summary', [
                'absent' => 1, 'late_clock_in' => 1, 'early_clock_out' => 1, 'no_clock_in' => 1, 'no_clock_out' => 1, 'sakit' => 1, 'cuti' => 2,
            ]));
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $summary = app(ReportService::class)->attendanceSummary($scoped, ['from' => '2026-11-30', 'to' => '2026-12-03']);
        $this->assertSame(0, array_sum($summary));
    }

    public function test_recap_includes_all_rows_beyond_pagination_but_not_current_day_absence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->count(25)->create();
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        $reports = app(ReportService::class);
        $filters = ['from' => '2026-11-30', 'to' => '2026-11-30'];
        $this->assertSame(0, $reports->attendanceSummary($admin, $filters)['absent']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(25, $reports->attendanceSummary($admin, $filters)['absent']);
        $this->assertSame(25, $reports->attendanceSummary($admin, $filters)['no_clock_in']);
    }
}
