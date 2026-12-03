<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardAttendanceTrendTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_trend_counts_clock_ins_within_seven_days_and_office_scope(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        $office = Office::factory()->create();
        $otherOffice = Office::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $employee = Employee::factory()->create(['office_id' => $office->id]);
        $otherEmployee = Employee::factory()->create(['office_id' => $otherOffice->id]);

        foreach ([
            [$employee, '2026-11-26', 'hadir', true],
            [$employee, '2026-11-27', 'terlambat', true],
            [$employee, '2026-11-30', 'hadir', false],
            [$employee, '2026-12-03', 'hadir', true],
            [$employee, '2026-12-04', 'hadir', true],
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

        $response = $this->actingAs($admin)->get('/admin?from=2026-12-03');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.trend', [
            ['date' => '2026-11-27', 'clock_ins' => 1, 'late' => 1],
            ['date' => '2026-11-28', 'clock_ins' => 0, 'late' => 0],
            ['date' => '2026-11-29', 'clock_ins' => 0, 'late' => 0],
            ['date' => '2026-11-30', 'clock_ins' => 0, 'late' => 0],
            ['date' => '2026-12-01', 'clock_ins' => 0, 'late' => 0],
            ['date' => '2026-12-02', 'clock_ins' => 0, 'late' => 0],
            ['date' => '2026-12-03', 'clock_ins' => 1, 'late' => 0],
        ]));
    }
}
