<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceBreakdown;
use App\Services\AttendanceService;
use App\Services\ReportService;
use App\Services\ReportWriter;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AttendanceRecapTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_breakdown_date_range_is_preserved_in_page_and_excel(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->create();
        $filters = ['view' => 'breakdown', 'period_mode' => 'range', 'period_month' => '2027-01', 'from' => '2026-12-22', 'to' => '2026-12-23'];
        $this->actingAs($admin)->get('/admin/attendance?'.http_build_query($filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.from', '2026-12-22')->where('filters.to', '2026-12-23')->where('filters.cutoff_day', null)->missing('filters.period_month'));
        $download = $this->get('/reports/export?'.http_build_query([...$filters, 'format' => 'xlsx']))->assertOk();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $this->assertSame('2026-12-22 s.d. 2026-12-23 | Rentang tanggal', $book->getActiveSheet()->getCell('A2')->getValue());
        $book->disconnectWorksheets();
        unset($filters['to']);
        $this->getJson('/admin/attendance?'.http_build_query($filters))->assertUnprocessable();
        $this->getJson('/reports/export?'.http_build_query([...$filters, 'format' => 'xlsx']))->assertUnprocessable();
    }

    public function test_breakdown_code_filter_matches_whole_codes_and_applies_before_pagination_and_export(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 18:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        app(WorkCalendarService::class)->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]));
        foreach (['AA Hadir' => null, 'BB IPC' => 'Izin Pulang Cepat', 'CC IPCAB' => 'Izin Pulang Cepat After Break'] as $name => $leave) {
            $employee = Employee::factory()->create(['name' => $name, 'office_id' => $office->id]);
            AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-21', 'status' => 'hadir',
                'check_in_at' => '2026-12-21 00:45:00', 'check_out_at' => '2026-12-21 09:00:00', 'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id]]);
            if ($leave !== null) {
                EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
                    'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Izin uji', 'details' => ['leave_type_name' => $leave]]);
            }
        }
        $filters = ['view' => 'breakdown', 'period_month' => '2027-01', 'office_id' => $office->id];
        $url = fn (array $extra) => '/admin/attendance?'.http_build_query([...$filters, ...$extra]);
        $this->actingAs($admin)->get($url(['breakdown_code' => 'H']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 3));
        $this->get($url(['breakdown_code' => 'IPC']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.name', 'BB IPC')->where('data.rows.data.0.daily_codes.2026-12-21', 'H/IPC'));
        $this->get($url(['breakdown_code' => 'IPCAB']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.name', 'CC IPCAB'));
        $this->get($url(['breakdown_code' => 'SDS']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 0));
        $this->get($url(['breakdown_code' => 'IPC', 'breakdown_codes' => 'single']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.name', 'BB IPC')->where('data.rows.data.0.daily_codes.2026-12-21', 'H'));
        Storage::fake('local');
        $download = $this->get('/reports/export?'.http_build_query([...$filters, 'breakdown_code' => 'IPC', 'format' => 'xlsx']))->assertOk();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $this->assertSame('BB IPC', $book->getActiveSheet()->getCell('C6')->getValue());
        $this->assertSame(6, $book->getActiveSheet()->getHighestRow());
        $book->disconnectWorksheets();
        DB::table('leave_types')->insert(['name' => 'Izin Pulang Cepat', 'active' => true, 'breakdown_code' => 'PCUJI']);
        $this->get($url(['breakdown_code' => 'PCUJI']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.daily_codes.2026-12-21', 'H/PCUJI'));
    }

    public function test_breakdown_dash_filter_matches_empty_dates_and_preserves_scope_in_page_and_export(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 18:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        app(WorkCalendarService::class)->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]));
        foreach (['AA Lengkap' => ['2026-12-20', '2026-12-21'], 'BB Strip' => ['2026-12-21'], 'CC Absent' => ['2026-12-20']] as $name => $dates) {
            $employee = Employee::factory()->create(['name' => $name, 'office_id' => $office->id, 'created_at' => '2026-11-01']);
            foreach ($dates as $date) {
                AttendanceSession::create([
                    'employee_id' => $employee->id, 'work_date' => $date, 'status' => 'hadir',
                    'check_in_at' => $date.' 00:45:00', 'check_out_at' => $date.' 09:00:00',
                    'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id],
                ]);
            }
        }
        Employee::factory()->create(['name' => 'DD Kantor lain', 'created_at' => '2026-11-01']);
        $filters = ['view' => 'breakdown', 'period_mode' => 'range', 'from' => '2026-12-20', 'to' => '2026-12-21', 'office_id' => $office->id, 'breakdown_code' => '-'];

        $this->actingAs($admin)->get('/admin/attendance?'.http_build_query($filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.breakdown_code', '-')->where('data.breakdown.legend.-', 'Tanpa kode kehadiran')
            ->where('data.rows.total', 1)->where('data.rows.data.0.name', 'BB Strip')
            ->missing('data.rows.data.0.daily_codes.2026-12-20')->where('data.rows.data.0.daily_codes.2026-12-21', 'H'));
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'breakdown_code' => 'A']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.name', 'CC Absent'));
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'period_mode' => 'month', 'period_month' => '2027-01']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 3));
        Storage::fake('local');

        $download = $this->get('/reports/export?'.http_build_query([...$filters, 'format' => 'xlsx']))->assertOk();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $this->assertSame(6, $book->getActiveSheet()->getHighestRow());
        $this->assertSame('BB Strip', $book->getActiveSheet()->getCell('C6')->getValue());
        $this->assertNull($book->getActiveSheet()->getCell('K6')->getValue());
        $this->assertSame('H', $book->getActiveSheet()->getCell('L6')->getValue());
        $book->disconnectWorksheets();
        $this->getJson('/admin/attendance?'.http_build_query([...$filters, 'breakdown_code' => '--']))->assertUnprocessable();
        $this->getJson('/reports/export?'.http_build_query([...$filters, 'breakdown_code' => '--', 'format' => 'xlsx']))->assertUnprocessable();
    }

    public function test_work_unit_filter_applies_to_attendance_absence_recap_and_breakdown_export(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 18:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create(['type' => 'KP']);
        $employees = [];
        foreach (['AA TI Hadir' => 'Divisi TI', 'AB TI Absent' => 'Divisi TI', 'BA Lain Hadir' => 'Divisi Lain', 'BB Lain Cuti' => 'Divisi Lain'] as $name => $unit) {
            $employees[] = Employee::factory()->create(['office_id' => $office->id, 'name' => $name, 'work_unit' => $unit, 'created_at' => '2026-11-01']);
        }
        app(WorkCalendarService::class)->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]));
        $shift = Shift::query()->where('name', 'Reguler')->firstOrFail();
        foreach ($employees as $employee) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-21']);
        }
        foreach ([$employees[0], $employees[2]] as $employee) {
            AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-21', 'status' => 'hadir',
                'check_in_at' => '2026-12-21 00:45:00', 'check_out_at' => '2026-12-21 09:00:00', 'schedule_snapshot' => [],
                'employee_snapshot' => ['office_id' => $office->id, 'name' => $employee->name, 'nip' => $employee->nip]]);
        }
        EmployeeRequest::create(['employee_id' => $employees[3]->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Cuti uji']);
        $filters = ['from' => '2026-12-21', 'to' => '2026-12-21', 'branch_id' => -$office->id, 'work_unit' => 'Divisi TI'];

        $this->actingAs($admin)->get('/admin/attendance?'.http_build_query($filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 2)->where('filters.work_unit', 'Divisi TI')
            ->where('data.rows.data', fn ($rows) => collect($rows)->pluck('employee_id')->sort()->values()->all() === [$employees[0]->id, $employees[1]->id]));
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'view' => 'recap']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 2)->where('data.rows.data.0.name', 'AA TI Hadir')->where('data.rows.data.1.name', 'AB TI Absent'));
        $disk = Storage::fake('local');
        $download = $this->get('/reports/export?'.http_build_query([...$filters, 'view' => 'breakdown', 'period_month' => '2027-01', 'format' => 'xlsx']))->assertOk();
        $book = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $this->assertSame('AA TI Hadir', $book->getActiveSheet()->getCell('C6')->getValue());
        $this->assertSame('AB TI Absent', $book->getActiveSheet()->getCell('C7')->getValue());
        $this->assertSame(7, $book->getActiveSheet()->getHighestRow());
        $book->disconnectWorksheets();
    }

    public function test_approved_partial_permissions_combine_with_attendance_in_summary_breakdown_and_excel(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 18:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        app(WorkCalendarService::class)->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5, 6]]));
        foreach ([
            ['07', 'IPC', '00:45', '07:00', 'approved'],
            ['08', 'IDT', '02:00', '09:00', 'approved'],
            ['09', 'IDT', '02:00', '07:00', 'approved'],
            ['10', 'IPC', '02:00', '07:00', 'approved'],
            ['11', 'IDT', '02:00', '07:00', 'submitted'],
            ['12', 'IDT', null, '09:00', 'approved'],
            ['14', 'IPC', null, null, 'approved'],
        ] as [$day, $code, $entry, $exit, $approval]) {
            $date = '2026-12-'.$day;
            EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
                'type' => 'cuti', 'status' => $approval, 'start_date' => $date, 'end_date' => $date, 'reason' => 'Izin uji',
                'details' => ['leave_type_name' => $code === 'IPC' ? 'Izin Pulang Cepat' : 'Izin Datang Terlambat']]);
            if ($entry !== null || $exit !== null) {
                AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => $date, 'status' => $day === '07' ? 'cuti' : 'hadir',
                    'check_in_at' => $entry ? $date.' '.$entry.':00' : null, 'check_out_at' => $exit ? $date.' '.$exit.':00' : null,
                    'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $employee->office_id]]);
            }
        }
        $filters = ['view' => 'breakdown', 'from' => '2026-12-07', 'to' => '2026-12-14', 'employee_id' => $employee->id, 'cutoff_day' => 20];
        $reports = app(ReportService::class);
        $rows = $reports->attendanceRecap($admin, $filters);
        $row = $rows->sole();
        $this->assertSame(['2026-12-07' => 'H/IPC', '2026-12-08' => 'H/IDT', '2026-12-09' => 'H/EO/IDT',
            '2026-12-10' => 'H/LI/IPC', '2026-12-11' => 'H/LI/EO', '2026-12-12' => 'H/NCI/IDT', '2026-12-14' => 'IPC'], $row['daily_codes']);
        $summary = app(AttendanceService::class)->summary($employee, $filters['from'], $filters['to']);
        foreach (['attendance_days' => 6, 'cuti' => 1, 'late_clock_in' => 2, 'early_clock_out' => 2, 'no_clock_in' => 1] as $metric => $expected) {
            $this->assertSame($expected, $row[$metric]);
            $this->assertSame($expected, isset($summary['dates'][$metric]) ? count($summary['dates'][$metric]) : count(array_filter($summary['day_statuses'], fn (string $status): bool => $status === $metric)));
        }
        $single = $reports->attendanceRecap($admin, [...$filters, 'breakdown_codes' => 'single'])->sole();
        $this->assertSame('H', $single['daily_codes']['2026-12-08']);
        $disk = Storage::fake('local');
        app(ReportWriter::class)->write($admin, $filters, 'xlsx', $disk->path('partial.xlsx'), $rows);
        $book = IOFactory::load($disk->path('partial.xlsx'));
        $this->assertSame('H/IPC', $book->getActiveSheet()->getCell('K6')->getValue());
        $this->assertSame('H/IDT', $book->getActiveSheet()->getCell('L6')->getValue());
        $book->disconnectWorksheets();
        DB::table('leave_types')->insert(['name' => 'Izin Datang Terlambat', 'active' => true, 'breakdown_code' => 'DTUJI']);
        $custom = $reports->attendanceRecap($admin, $filters)->sole();
        $this->assertSame('H/DTUJI', $custom['daily_codes']['2026-12-08']);
    }

    public function test_breakdown_reads_the_current_leave_code_for_an_existing_approved_request(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        $id = DB::table('leave_types')->insertGetId(['name' => 'Cuti Uji', 'active' => true, 'breakdown_code' => 'CU']);
        EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-18', 'end_date' => '2026-12-18',
            'reason' => 'Uji rekap', 'details' => ['leave_type_id' => $id, 'leave_type_name' => 'Cuti Uji'],
        ]);
        $this->actingAs($admin)->put('/admin/leave-types/'.$id, ['name' => 'Cuti Uji', 'active' => true, 'breakdown_code' => 'cutx'])
            ->assertSessionHasNoErrors();

        $this->get('/admin/attendance?view=breakdown&period_month=2026-12&office_id='.$employee->office_id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.breakdown.legend.CUTX', 'Cuti Uji')
            ->where('data.rows.data.0.daily_codes.2026-12-18', 'CUTX'));
    }

    public function test_collective_leave_exempts_regular_staff_and_counts_attendance_for_special_shifts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $regular = Employee::factory()->create(['name' => 'Staf Uji', 'position' => 'Staf']);
        $special = Employee::factory()->create(['name' => 'Satpam Khusus', 'position' => 'Satpam', 'office_id' => $regular->office_id]);
        $flexible = Employee::factory()->create(['name' => 'Satpam Fleksibel', 'position' => 'Satpam', 'office_id' => $regular->office_id]);
        $calendar = app(WorkCalendarService::class);
        $calendar->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]));
        $calendar->assignCustomSchedule($admin, ['name' => 'Jaga libur', 'employee_ids' => [$special->id], 'from' => '2026-12-24', 'to' => '2026-12-24'], [
            4 => ['start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0],
        ]);
        DB::table('flexible_attendance_rules')->insert(['effective_from' => '2026-12-23', 'positions' => '["satpam"]']);
        $this->assertSame([], $calendar->range($regular, '2026-12-24', '2026-12-24'));
        $this->assertSame('Jaga libur', $calendar->range($special, '2026-12-24', '2026-12-24')[0]['name']);
        $this->assertTrue($calendar->range($flexible, '2026-12-24', '2026-12-24')[0]['flexible']);
        $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Jakarta'));
        foreach ([$special, $flexible] as $employee) {
            AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-24', 'status' => 'hadir',
                'check_in_at' => '2026-12-24 00:45:00', 'check_out_at' => '2026-12-24 09:00:00',
                'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $employee->office_id]]);
        }

        $rows = app(ReportService::class)->attendanceRecap($admin, ['view' => 'breakdown', 'from' => '2026-12-24', 'to' => '2026-12-24'])->keyBy('employee_id');

        $this->assertSame(0, $rows[$regular->id]['absent']);
        $this->assertSame(1, $rows[$regular->id]['holidays']);
        $this->assertArrayNotHasKey('2026-12-24', $rows[$regular->id]['daily_codes']);
        $this->assertSame('H', $rows[$special->id]['daily_codes']['2026-12-24']);
        $this->assertSame('H', $rows[$flexible->id]['daily_codes']['2026-12-24']);
        $this->actingAs($admin)->get('/admin/schedules?calendar_year=2026')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.holidays', fn ($holidays) => collect($holidays)->contains('date', '2026-12-24')));
    }

    public function test_breakdown_uses_the_month_cutoff_and_exports_the_same_daily_codes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 18:00:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        $employee = Employee::factory()->create(['office_id' => $office->id, 'nip' => '00123', 'created_at' => '2026-11-01', 'phone' => '081234567890', 'email' => 'pegawai@example.test']);
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        DB::table('holidays')->insert(['date' => '2026-11-23', 'name' => 'Libur uji']);
        AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-11-24', 'status' => 'terlambat',
            'check_in_at' => '2026-11-24 01:00:00', 'check_out_at' => '2026-11-24 09:00:00', 'late_minutes' => 15,
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id]]);
        AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-11-26', 'status' => 'hadir',
            'check_out_at' => '2026-11-26 09:00:00',
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id]]);
        AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-11-27', 'status' => 'hadir',
            'check_in_at' => '2026-11-27 00:44:00',
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id]]);

        $this->actingAs($admin)->get('/admin/attendance?view=breakdown&period_month=2026-12&office_id='.$office->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.from', '2026-11-21')->where('filters.to', '2026-12-20')
            ->where('data.rows.total', 1)->where('data.rows.data.0.phone', '081234567890')->where('data.rows.data.0.email', 'pegawai@example.test')
            ->where('data.breakdown.identity.phone', 'Nomor telepon')->where('data.breakdown.identity.email', 'Email')
            ->missing('data.rows.data.0.daily_codes.2026-11-23')
            ->where('data.rows.data.0.daily_codes.2026-11-24', 'H/LI')->where('data.rows.data.0.late_clock_in', 1)
            ->where('data.rows.data.0.daily_codes.2026-11-25', 'A')
            ->where('data.rows.data.0.daily_codes.2026-11-26', 'H/NCI')->where('data.rows.data.0.no_clock_in', 1)
            ->where('data.rows.data.0.daily_codes.2026-11-27', 'H/NCO')->where('data.rows.data.0.no_clock_out', 1));

        $this->get('/reports/export?view=breakdown&format=xlsx&period_month=2026-12&office_id='.$office->id)
            ->assertOk()->assertDownload('rekap-breakdown-2026-11-21_sd_2026-12-20.xlsx');
        $workbook = IOFactory::load($disk->path(DB::table('report_exports')->where('user_id', $admin->id)->value('path')));
        $sheet = $workbook->getActiveSheet();
        $this->assertStringNotContainsString('Belum tercatat', $sheet->getCell('A3')->getValue());
        $this->assertStringNotContainsString('Early In', $sheet->getCell('A3')->getValue());
        $this->assertSame('November 2026', $sheet->getCell('K4')->getValue());
        $this->assertSame('Desember 2026', $sheet->getCell('U4')->getValue());
        $this->assertSame('00123', $sheet->getCell('B6')->getValue());
        $this->assertSame('Nomor telepon', $sheet->getCell('I4')->getValue());
        $this->assertSame('Email', $sheet->getCell('J4')->getValue());
        $this->assertSame('081234567890', $sheet->getCell('I6')->getValue());
        $this->assertSame('pegawai@example.test', $sheet->getCell('J6')->getValue());
        $this->assertSame('H/LI', $sheet->getCell('N6')->getValue());
        $this->assertSame('A', $sheet->getCell('O6')->getValue());
        $this->assertSame('H/NCI', $sheet->getCell('P6')->getValue());
        $this->assertSame('H/NCO', $sheet->getCell('Q6')->getValue());
        $this->assertSame('E5F0FF', $sheet->getStyle('K5')->getFill()->getStartColor()->getRGB());
        $this->assertSame('F3F4F6', $sheet->getStyle('K6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('F3F4F6', $sheet->getStyle('L6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('F3F4F6', $sheet->getStyle('M6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('FEF3C7', $sheet->getStyle('N6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('FEE2E2', $sheet->getStyle('O6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('DCFCE7', $sheet->getStyle('P6')->getFill()->getStartColor()->getRGB());
        $this->assertSame('DCFCE7', $sheet->getStyle('Q6')->getFill()->getStartColor()->getRGB());
        $workbook->disconnectWorksheets();

        $singleFilters = 'view=breakdown&period_month=2026-12&breakdown_codes=single&office_id='.$office->id;
        $this->get('/admin/attendance?'.$singleFilters)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.breakdown_codes', 'single')
            ->where('data.rows.data.0.daily_codes.2026-11-24', 'H')
            ->where('data.rows.data.0.daily_codes.2026-11-25', 'A')
            ->where('data.rows.data.0.late_clock_in', 1));
        $singleExport = $this->get('/reports/export?'.$singleFilters.'&format=xlsx')->assertOk();
        $workbook = IOFactory::load($singleExport->baseResponse->getFile()->getPathname());
        $this->assertSame('H', $workbook->getActiveSheet()->getCell('N6')->getValue());
        $this->assertSame('A', $workbook->getActiveSheet()->getCell('O6')->getValue());
        $this->assertSame('DCFCE7', $workbook->getActiveSheet()->getStyle('N6')->getFill()->getStartColor()->getRGB());
        $workbook->disconnectWorksheets();

        $this->get('/admin/attendance?view=breakdown&period_month=2027-01')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.from', '2026-12-21')->where('filters.to', '2027-01-20')
            ->where('data.breakdown.dates.2026-12-24.highlight', '#FCE8EA')->where('data.breakdown.dates.2026-12-24.label', '2026-12-24 · Cuti bersama nasional'));
        $settings = ['token_days' => 60, 'theme_colors' => ['#087D81'], 'login_colors' => ['#DFEDF7']];
        $this->put(route('settings.application.update'), [...$settings, 'attendance_cutoff_day' => 32])
            ->assertSessionHasErrors('attendance_cutoff_day');
        $this->put(route('settings.application.update'), [...$settings, 'attendance_cutoff_day' => 31])
            ->assertRedirect(route('admin.page', ['page' => 'settings']))->assertSessionHasNoErrors();
        $this->get('/admin/attendance?view=breakdown&period_month=2027-02')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.from', '2027-02-01')->where('filters.to', '2027-02-28'));
    }

    public function test_pdf_recap_with_all_offices_fits_the_standard_memory_limit(): void
    {
        $disk = Storage::fake('local');
        $rows = collect(range(1, 1470))->map(fn (int $number): array => [
            'nip' => 'UJI-'.$number,
            'name' => 'Pegawai Uji Semua Cabang '.$number,
            'office_name' => 'Kantor Cabang Pengujian',
            'work_days' => 1, 'attendance_days' => 1, 'absent' => 0, 'late_clock_in' => 0, 'early_clock_out' => 0,
            'no_clock_in' => 0, 'no_clock_out' => 1, 'sakit' => 0, 'cuti' => 0, 'izin' => 0, 'unrecorded' => 0,
        ]);
        $path = $disk->path('rekap-semua-cabang.pdf');
        app(ReportWriter::class)->write(new User, ['view' => 'recap', 'from' => '2026-12-14', 'to' => '2026-12-14'], 'pdf', $path, $rows);

        $pdf = $disk->get('rekap-semua-cabang.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertMatchesRegularExpression('~/Type\s*/Pages\b[\s\S]*?/Count\s+[1-9]\d+~', $pdf);
    }

    public function test_breakdown_exports_a_full_month_for_all_offices(): void
    {
        $disk = Storage::fake('local');
        $filters = AttendanceBreakdown::period(['view' => 'breakdown', 'period_month' => '2027-01']);
        $dailyCodes = array_fill_keys(array_keys(AttendanceBreakdown::dates($filters)), 'H');
        $rows = collect(range(1, 1470))->map(fn (int $number): array => [
            ...array_fill_keys(array_keys(AttendanceBreakdown::TOTALS), 0),
            'nip' => 'UJI-'.$number, 'name' => 'Pegawai '.$number, 'office_name' => 'Kantor Uji',
            'work_unit' => 'Operasional', 'position' => 'Analis', 'job_level' => 'Staf', 'employee_status' => 'Aktif',
            'daily_codes' => $dailyCodes, 'work_days' => 31, 'attendance_days' => 31,
        ]);
        $path = $disk->path('breakdown.xlsx');
        app(ReportWriter::class)->write(new User, $filters, 'xlsx', $path, $rows);

        $archive = new \ZipArchive;
        $this->assertTrue($archive->open($path));
        try {
            $this->assertStringContainsString('r="1475"', $archive->getFromName('xl/worksheets/sheet1.xml'));
        } finally {
            $archive->close();
        }
    }

    public function test_pdf_detail_with_all_offices_downloads_at_the_standard_memory_limit(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $filters = ['from' => '2026-12-14', 'to' => '2026-12-14', 'format' => 'pdf'];
        $rows = LazyCollection::range(1, 1470)->map(fn (int $number) => new AttendanceSession([
            'work_date' => '2026-12-14', 'status' => 'hadir', 'check_in_at' => '2026-12-14 00:45:00',
            'employee_snapshot' => ['nip' => 'UJI-'.$number, 'name' => 'Pegawai Uji Detail '.$number, 'office_name' => 'Kantor Cabang Pengujian'],
        ]));
        $this->partialMock(ReportService::class, function ($reports) use ($admin, $filters, $rows): void {
            $reports->shouldReceive('attendanceExceeds')->once()->withArgs(fn (User $user, array $data, int $limit): bool => $user->is($admin) && $data === $filters && $limit === 5000)->andReturnFalse();
            $reports->shouldReceive('attendanceRows')->once()->withArgs(fn (User $user, array $data): bool => $user->is($admin) && $data === $filters)->andReturn($rows);
        });

        $this->actingAs($admin)->get('/reports/export?'.http_build_query($filters))->assertOk()->assertDownload('kehadiran-2026-12-14_sd_2026-12-14.pdf');
        $pdf = $disk->get(DB::table('report_exports')->where('user_id', $admin->id)->value('path'));
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertMatchesRegularExpression('~/Type\s*/Pages\b[\s\S]*?/Count\s+[1-9]\d+~', $pdf);
    }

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
                'check_in_at' => $complete ? '2026-11-30 00:55:00' : now(), 'check_out_at' => $complete ? '2026-11-30 08:40:00' : null,
                'late_minutes' => $complete ? 10 : 0, 'early_minutes' => $complete ? 20 : 0,
                'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id],
            ]);
        }
        foreach ([[$staff[3], 'sakit', 'approved', '2026-11-30'], [$staff[4], 'cuti', 'approved', '2026-12-03'], [$staff[4], 'cuti', 'approved', '2026-12-03'], [$staff[0], 'sakit', 'submitted', '2026-11-30']] as [$employee, $type, $status, $end]) {
            EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
                'type' => $type, 'status' => $status, 'start_date' => '2026-11-30', 'end_date' => $end, 'reason' => 'Keperluan pegawai']);
        }
        EmployeeRequest::create(['employee_id' => $staff[0]->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
            'type' => 'izin', 'status' => 'approved', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'reason' => 'Dinas luar']);
        AttendanceSession::create(['employee_id' => $staff[0]->id, 'work_date' => '2026-12-02', 'status' => 'hadir',
            'check_in_at' => '2026-12-02 00:45:00', 'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id]]);
        Employee::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $this->actingAs($admin)->get('/admin/attendance?view=recap&status=alpha&from=2026-11-30&to=2026-12-03&branch_id=-'.$office->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 5)->has('data.rows.data', 5)
            ->where('data.rows.data', function ($rows) use ($staff): bool {
                $employees = collect($rows)->keyBy('employee_id');
                $this->assertSame(3, $employees[$staff[0]->id]['work_days']);
                $this->assertSame(0, $employees[$staff[0]->id]['attendance_days']);
                $this->assertSame(1, $employees[$staff[1]->id]['attendance_days']);
                $this->assertSame(1, $employees[$staff[2]->id]['attendance_days']);
                $this->assertSame(1, $employees[$staff[0]->id]['absent']);
                $this->assertSame(1, $employees[$staff[0]->id]['izin']);
                $this->assertSame(1, $employees[$staff[0]->id]['unrecorded']);
                $this->assertSame(1, $employees[$staff[1]->id]['late_clock_in']);
                $this->assertSame(1, $employees[$staff[1]->id]['early_clock_out']);
                $this->assertSame(1, $employees[$staff[2]->id]['no_clock_out']);
                $this->assertSame(1, $employees[$staff[3]->id]['sakit']);
                $this->assertSame(2, $employees[$staff[4]->id]['cuti']);
                foreach ($employees as $row) {
                    $this->assertSame($row['work_days'], array_sum(array_intersect_key($row, array_flip(['attendance_days', 'absent', 'sakit', 'cuti', 'izin', 'unrecorded']))));
                }

                return true;
            }));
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
        $this->assertSame(0, $reports->attendanceSummary($admin, $filters)['no_clock_in']);
    }

    public function test_recap_breakdown_matches_the_count_and_returns_only_in_scope_attendance_and_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        $attendance = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-11-30', 'status' => 'hadir',
            'check_in_at' => '2026-11-30 00:45:00', 'schedule_snapshot' => [],
            'employee_snapshot' => ['office_id' => $employee->office_id],
        ]);
        $leave = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01',
            'reason' => 'Alasan uji', 'details' => ['leave_type_name' => 'Cuti tahunan'],
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'Asia/Jakarta'));
        $filters = ['from' => '2026-11-30', 'to' => '2026-12-02', 'office_id' => $employee->office_id];
        $recap = app(ReportService::class)->attendanceRecap($admin, [...$filters, 'employee_id' => $employee->id])->sole();
        $url = fn (string $metric) => route('attendance.recap.detail', ['employee' => $employee, ...$filters, 'metric' => $metric]);

        $this->actingAs($admin)->getJson($url('no_clock_out'))->assertOk()->assertJsonCount($recap['no_clock_out'], 'data')
            ->assertJsonPath('data.0.date', '2026-11-30')->assertJsonPath('data.0.session_id', $attendance->id)
            ->assertJsonPath('data.0.check_out_at', null);
        $this->getJson($url('cuti'))->assertOk()->assertJsonCount($recap['cuti'], 'data')
            ->assertJsonPath('data.0.date', '2026-12-01')->assertJsonPath('data.0.request.id', $leave->id)
            ->assertJsonPath('data.0.request.label', 'Cuti tahunan')->assertJsonMissingPath('data.0.request.reason');
        $this->getJson($url('work_days'))->assertOk()->assertJsonCount($recap['work_days'], 'data')
            ->assertJsonPath('data.2.status', 'unrecorded');
        $this->getJson($url('unknown'))->assertUnprocessable();

        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->getJson($url('cuti'))->assertNotFound();
    }

    public function test_recap_counts_scheduled_sunday_and_counts_both_clock_actions_as_one_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        [$regular, $scheduledSunday] = Employee::factory()->count(2)->create(['office_id' => $office->id]);
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        WorkSchedule::create(['employee_id' => $scheduledSunday->id, 'work_date' => '2026-12-06', 'shift_id' => $shift->id]);
        $attendance = [
            'employee_id' => $scheduledSunday->id, 'work_date' => '2026-12-06', 'status' => 'hadir',
            'check_in_at' => '2026-12-06 00:45:00', 'check_out_at' => '2026-12-06 09:00:00',
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id],
        ];
        AttendanceSession::create($attendance);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00:00', 'Asia/Jakarta'));

        $rows = app(ReportService::class)->attendanceRecap($admin, ['from' => '2026-12-06', 'to' => '2026-12-07'])->keyBy('employee_id');

        $this->assertSame(1, $rows[$regular->id]['work_days']);
        $this->assertSame(0, $rows[$regular->id]['attendance_days']);
        $this->assertSame(2, $rows[$scheduledSunday->id]['work_days']);
        $this->assertSame(1, $rows[$scheduledSunday->id]['attendance_days']);
    }

    public function test_recap_counts_scheduled_dates_before_semar_registration_without_counting_off_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $calendar = app(WorkCalendarService::class);
        $historical = Shift::create(['name' => 'Pola lama', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2]]);
        $calendar->activate($admin, $historical);
        DB::table('holidays')->insert(['date' => '2026-11-24', 'name' => 'Libur uji']);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 07:00:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();
        DB::table('employee_assignments')->insert([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'valid_from' => '2026-12-16',
        ]);
        $current = Shift::create(['name' => 'Pola aktif', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5, 6]]);
        $calendar->activate($admin, $current);

        $row = app(ReportService::class)->attendanceRecap($admin, [
            'view' => 'recap', 'from' => '2026-11-21', 'to' => '2026-11-25', 'employee_id' => $employee->id,
        ])->sole();

        $this->assertSame(2, $row['work_days']);
        $this->assertSame(0, $row['attendance_days']);
        $this->assertSame(2, $row['absent']);
        $this->assertSame(0, $row['unrecorded']);
        $this->assertSame('2026-12-16', $employee->fresh()->created_at->setTimezone('Asia/Jakarta')->toDateString());
        $this->assertSame([], $calendar->range($employee, '2026-11-21', '2026-11-22'));
    }

    public function test_recap_exports_all_filtered_employees_in_excel_and_pdf(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        Employee::factory()->count(50)->create(['office_id' => $office->id]);
        $recorded = Employee::factory()->create(['name' => 'AAA Pegawai Uji', 'office_id' => $office->id]);
        AttendanceSession::create([
            'employee_id' => $recorded->id, 'work_date' => today('Asia/Jakarta')->toDateString(), 'status' => 'terlambat',
            'check_in_at' => now(), 'check_out_at' => now()->addHour(), 'late_minutes' => 70, 'early_minutes' => 15,
            'employee_snapshot' => ['office_id' => $office->id, 'name' => $recorded->name, 'nip' => $recorded->nip, 'office_name' => $office->name], 'schedule_snapshot' => [],
        ]);
        $excluded = Employee::factory()->create();
        $filters = ['view' => 'recap', 'from' => today('Asia/Jakarta')->toDateString(), 'to' => today('Asia/Jakarta')->toDateString(), 'office_id' => $office->id];
        $this->actingAs($admin)->get('/admin/attendance?'.http_build_query($filters))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 51)->has('data.rows.data', 50));
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'page' => 2]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 51)->has('data.rows.data', 1));
        $excel = $this->get('/reports/export?'.http_build_query([...$filters, 'format' => 'xlsx']))->assertOk()
            ->assertDownload('rekap-kehadiran-'.$filters['from'].'_sd_'.$filters['to'].'.xlsx');
        $path = $excel->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(52, $sheet->getHighestRow());
            $this->assertSame(['NIP', 'Pegawai', 'Kantor', 'Hari kerja', 'Kehadiran', 'Absent', 'Sakit', 'Cuti', 'Izin', 'Late Clock In', 'Early Clock Out', 'No Clock In', 'No Clock Out'], $sheet->rangeToArray('A1:M1')[0]);
            $this->assertSame($recorded->nip, $sheet->getCell('A2')->getValue());
            $this->assertSame(array_fill(0, 10, 0), $sheet->rangeToArray('D2:M2', null, true, false)[0]);
            $this->assertNotContains($excluded->nip, array_column($sheet->toArray(), 0));
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $pdf = $this->get('/reports/export?'.http_build_query([...$filters, 'format' => 'pdf']))->assertOk()
            ->assertDownload('rekap-kehadiran-'.$filters['from'].'_sd_'.$filters['to'].'.pdf');
        $path = $pdf->baseResponse->getFile()->getPathname();
        try {
            $this->assertStringStartsWith('%PDF-', file_get_contents($path));
        } finally {
            unlink($path);
        }
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->assertCount(0, app(ReportService::class)->attendanceRecap($scoped, $filters));
    }

    public function test_download_history_lists_ready_exports_and_reuses_the_original_excel_file(): void
    {
        Storage::fake('local');
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $filters = ['from' => '2026-11-30', 'to' => '2026-12-01'];
        DB::table('report_exports')->insert([
            'user_id' => $admin->id, 'format' => 'xlsx', 'status' => 'pending',
            'filters' => json_encode($filters), 'office_ids' => '[]', 'expires_at' => now()->addDay(),
        ]);

        $name = 'kehadiran-2026-11-30_sd_2026-12-01.xlsx';
        $export = $this->actingAs($admin)->get('/reports/export?'.http_build_query([...$filters, 'format' => 'xlsx']))
            ->assertOk()->assertDownload($name);
        $history = $this->get('/admin/attendance')->assertOk()->assertInertia(
            fn (Assert $page) => $page->reloadOnly('data.exports', fn (Assert $partial) => $partial
                ->has('data.exports', 1)->missing('data.rows')
                ->where('data.exports.0.from', $filters['from'])->where('data.exports.0.to', $filters['to'])
                ->has('data.exports.0.download_url')),
        );
        $url = data_get($history->viewData('page'), 'props.data.exports.0.download_url');
        $original = file_get_contents($export->baseResponse->getFile()->getPathname());
        $this->assertSame($original, $this->get($url)->assertOk()->assertDownload($name)->streamedContent());
        $this->assertSame($original, $this->get($url)->assertOk()->assertDownload($name)->streamedContent());
    }
}
