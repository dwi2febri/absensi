<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardAttendanceTrendTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_trend_counts_attendance_exceptions_within_seven_days_and_office_scope(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        $office = Office::factory()->create();
        $otherOffice = Office::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $employee = Employee::factory()->create(['office_id' => $office->id]);
        $otherEmployee = Employee::factory()->create(['office_id' => $otherOffice->id]);

        foreach ([
            [$employee, '2026-11-26', 'terlambat', true],
            [$employee, '2026-11-27', 'terlambat', true],
            [$employee, '2026-11-30', 'hadir', false],
            [$employee, '2026-12-03', 'terlambat', true],
            [$employee, '2026-12-04', 'terlambat', true],
            [$otherEmployee, '2026-12-03', 'terlambat', true],
        ] as [$staff, $date, $status, $clockedIn]) {
            AttendanceSession::create([
                'employee_id' => $staff->id,
                'work_date' => $date,
                'status' => $status,
                'check_in_at' => $clockedIn ? $date.' 07:45:00' : null,
                'check_out_at' => $date.' 16:00:00',
                'schedule_snapshot' => [],
                'employee_snapshot' => ['office_id' => $staff->office_id],
            ]);
        }

        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0]);
        $absentEmployee = Employee::factory()->create(['office_id' => $office->id]);
        foreach ([
            [$employee, '2026-11-30'],
            [$employee, '2026-12-01'],
            [$employee, '2026-12-02'],
            [$absentEmployee, '2026-12-02'],
            [$absentEmployee, '2026-12-03'],
        ] as [$staff, $date]) {
            WorkSchedule::create(['employee_id' => $staff->id, 'shift_id' => $shift->id, 'work_date' => $date]);
        }
        foreach ([
            [$employee, 'cuti', 'approved', '2026-11-29', '2026-11-30'],
            [$employee, 'sakit', 'approved', '2026-12-01', '2026-12-01'],
            [$employee, 'izin', 'approved', '2026-12-02', '2026-12-02'],
            [$absentEmployee, 'izin', 'submitted', '2026-12-02', '2026-12-02'],
        ] as [$staff, $type, $status, $from, $to]) {
            EmployeeRequest::create([
                'employee_id' => $staff->id, 'office_id' => $office->id, 'approver_id' => $admin->id, 'type' => $type, 'status' => $status,
                'start_date' => $from, 'end_date' => $to, 'reason' => 'Pengajuan tes',
            ]);
        }
        foreach ([
            [$absentEmployee, 'approved', '2026-11-26', '2026-11-28'],
            [$absentEmployee, 'approved', '2026-11-25', '2026-11-26'],
            [$absentEmployee, 'submitted', '2026-12-02', '2026-12-02'],
            [$otherEmployee, 'approved', '2026-11-29', '2026-11-30'],
        ] as [$staff, $status, $from, $to]) {
            EmployeeRequest::create([
                'employee_id' => $staff->id, 'office_id' => $staff->office_id, 'approver_id' => $admin->id,
                'type' => 'cuti', 'status' => $status, 'start_date' => $from, 'end_date' => $to, 'reason' => 'Pengajuan tes',
                'details' => ['leave_type_id' => 999, 'leave_type_name' => 'Cuti khusus'],
            ]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00:00', 'Asia/Jakarta'));

        DB::table('holidays')->insert(['date' => '2026-11-27', 'name' => 'Hari libur uji', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->actingAs($admin)->get('/admin?from=2026-12-03');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.trend', [
            ['date' => '2026-11-27', 'is_holiday' => true, 'late' => 1, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0],
            ['date' => '2026-11-28', 'is_holiday' => false, 'late' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0],
            ['date' => '2026-11-29', 'is_holiday' => true, 'late' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0],
            ['date' => '2026-11-30', 'is_holiday' => false, 'late' => 0, 'cuti' => 1, 'sakit' => 0, 'izin' => 0, 'alpha' => 0],
            ['date' => '2026-12-01', 'is_holiday' => false, 'late' => 0, 'cuti' => 0, 'sakit' => 1, 'izin' => 0, 'alpha' => 0],
            ['date' => '2026-12-02', 'is_holiday' => false, 'late' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 1, 'alpha' => 1],
            ['date' => '2026-12-03', 'is_holiday' => false, 'late' => 1, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0],
        ])->where('data.leave_types', [
            ['label' => 'Cuti khusus', 'count' => 1],
            ['label' => 'Cuti tahunan', 'count' => 1],
        ])->has('data.branches', 1)->where('data.branches.0.id', $office->id)
            ->where('data.branches.0.present', 1)->where('data.branches.0.late', 1));
    }
}
