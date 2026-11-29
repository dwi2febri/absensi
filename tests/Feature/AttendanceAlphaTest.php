<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceAlphaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_alpha_appears_at_midnight_for_scheduled_staff_without_check_in_or_approved_absence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $missing = Employee::factory()->create();
        $present = Employee::factory()->create();
        $excused = Employee::factory()->create();
        Employee::factory()->create(['active' => false]);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        DB::table('holidays')->insert(['date' => '2026-12-01', 'name' => 'Libur uji']);

        AttendanceSession::create(['employee_id' => $present->id, 'work_date' => '2026-11-30', 'status' => 'hadir',
            'check_in_at' => now(), 'schedule_snapshot' => [], 'employee_snapshot' => ['name' => $present->name, 'nip' => $present->nip, 'office_id' => $present->office_id, 'office_name' => 'Kantor saat absen']]);
        EmployeeRequest::create(['employee_id' => $excused->id, 'office_id' => $excused->office_id, 'approver_id' => $admin->id,
            'type' => 'izin', 'status' => 'approved', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'reason' => 'Izin disetujui']);
        $url = '/admin/attendance?from=2026-11-30&to=2026-12-02';
        $this->travelTo(CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Jakarta'));
        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.status', 'hadir'));

        $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Jakarta'));
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2));
        $this->travelTo(CarbonImmutable::parse('2026-12-03 00:00:00', 'Asia/Jakarta'));
        Employee::factory()->create();
        $this->get($url.'&status=alpha')->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)
            ->where('data.rows.data.0.employee_id', $missing->id)->where('data.rows.data.0.status', 'alpha')
            ->where('data.rows.data.0.work_date', '2026-11-30')->where('data.rows.data.0.check_in_at', null));
        $this->assertDatabaseCount('attendance_sessions', 1);
    }

    public function test_manual_schedule_uses_office_on_work_date_and_exports_alpha(): void
    {
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $original = Office::factory()->create();
        $employee = Employee::factory()->create();
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0]);
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-11-30']);
        DB::table('employee_assignments')->insert([
            ['employee_id' => $employee->id, 'office_id' => $original->id, 'valid_from' => '2026-11-30', 'valid_until' => '2026-12-01'],
            ['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'valid_from' => '2026-12-01', 'valid_until' => null],
        ]);
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $original->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 00:00:00', 'Asia/Jakarta'));
        $filters = '?from=2026-11-30&to=2026-12-01&status=alpha';

        $this->actingAs($admin)->get('/admin/attendance'.$filters)->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)
            ->where('data.rows.data.0.employee_snapshot.office_name', $original->name));
        $this->get('/admin/attendance'.$filters.'&office_id='.$employee->office_id)
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 0));
        $response = $this->get('/reports/export'.$filters.'&format=csv')->assertOk()->assertDownload('kehadiran.csv');
        $stream = fopen($response->baseResponse->getFile()->getPathname(), 'r');
        $headers = fgetcsv($stream, escape: '');
        $cells = fgetcsv($stream, escape: '');
        fclose($stream);
        $row = array_combine($headers, $cells);
        $this->assertSame('Alpha', $row['Status']);
        $this->assertSame('Ya', $row['Alpha']);
        $this->assertSame('', $row['Masuk WIB']);
    }
}
