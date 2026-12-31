<?php

namespace Tests\Feature;

use App\Jobs\GenerateReport;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\FacePhotoMatcher;
use App\Services\ReadOnlySimpegSource;
use App\Services\ReportService;
use App\Services\ReportWriter;
use App\Services\SimpegService;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Database\Seeders\OfficeSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HadirTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function staff(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:55:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();
        $user = $employee->user_id ? User::findOrFail($employee->user_id) : null;
        $admin = User::factory()->create(['role' => 'super_admin']);
        $token = $user->createToken('test', ['mobile'], now()->addDay())->plainTextToken;
        DB::table('employee_devices')->insert(['employee_id' => $employee->id, 'device_id' => 'iphone-test', 'name' => 'iPhone test', 'platform' => 'ios', 'active' => true]);
        DB::table('face_enrollments')->insert(['employee_id' => $employee->id, 'provider_reference' => 'ref-employee', 'enrolled_by' => $admin->id]);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '17:00', 'grace_minutes' => 0]);
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-11-30']);

        return [$employee, $user, $admin, $token];
    }

    public function test_location_audit_preserves_device_and_server_failure_details(): void
    {
        $this->withoutVite();
        [$employee, $user, $admin, $token] = $this->staff();
        $this->location($employee, $admin);

        $report = ['action' => 'check-out', 'code' => 'GPS_TIMEOUT', 'device_id' => 'iphone-test'];
        $this->withToken($token)->postJson('/api/v1/attendance/location-failures', [...$report, 'device_id' => 'unknown'])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/attendance/location-failures', $report)->assertNoContent();
        $payload = $this->capture($token, extra: ['latitude' => -8.0]);
        $this->withToken($token)->withHeader('Idempotency-Key', 'location-audit-test')
            ->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', 'OUTSIDE_RADIUS');
        $this->withToken($token)->postJson('/api/v1/attendance/check-in', [...$payload, 'latitude' => 91])->assertUnprocessable()->assertJsonValidationErrors('latitude');

        $this->face(matched: false);
        $checkout = $this->capture($token, 'check-out');
        $this->withToken($token)->withHeader('Idempotency-Key', 'face-audit-test')
            ->postJson('/api/v1/attendance/check-out', $checkout)->assertUnprocessable()->assertJsonPath('error.code', 'FACE_MISMATCH');
        $this->withToken($token)->postJson('/api/v1/attendance/challenges', [
            'device_id' => 'unknown',
            'action' => 'check-in',
        ])->assertForbidden();

        $this->assertDatabaseCount('attendance_events', 0);
        $this->withToken('')->actingAs($admin)->get('/admin/audit-logs?audit_tab=failed&from=2026-11-30&to=2026-11-30')
            ->assertInertia(fn (Assert $page) => $page
                ->where('data.tab', 'failed')
                ->where('filters.audit_tab', 'failed')
                ->where('data.rows.total', 5)
                ->where('data.rows.data.0.action', 'attendance.failed')
                ->where('data.rows.data.0.changes.code', 'CHALLENGE_DENIED')
                ->where('data.rows.data.0.changes.attendance_action', 'check-in')
                ->where('data.rows.data.1.action', 'attendance.failed')
                ->where('data.rows.data.1.changes.code', 'FACE_MISMATCH')
                ->where('data.rows.data.1.changes.attendance_action', 'check-out')
                ->where('data.rows.data.1.changes.longitude', 110.4)
                ->missing('data.rows.data.1.changes.face_capture')
                ->where('data.rows.data.2.changes.code', 'LOCATION_INPUT_INVALID')
                ->where('data.rows.data.2.changes.latitude', 91)
                ->where('data.rows.data.3.action', 'attendance.location_server_failed')
                ->where('data.rows.data.3.changes.code', 'OUTSIDE_RADIUS')
                ->where('data.rows.data.3.changes.latitude', -8)
                ->where('data.rows.data.3.changes.longitude', 110.4)
                ->where('data.rows.data.3.changes.device_name', 'iPhone test')
                ->where('data.rows.data.4.action', 'attendance.location_device_failed')
                ->where('data.rows.data.4.changes.attendance_action', 'check-out')
                ->where('data.rows.data.4.changes.code', 'GPS_TIMEOUT')
                ->where('data.rows.data.4.changes.latitude', null));
    }

    private function location(Employee $employee, User $admin, float $latitude = -7.0, array $extra = []): AttendanceLocation
    {
        $location = AttendanceLocation::factory()->create(['latitude' => $latitude, 'office_id' => $employee->office_id]);
        LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $location->id, 'valid_from' => '2026-01-01', 'allow_check_in' => true, 'allow_check_out' => true, 'assigned_by' => $admin->id, 'assignment_reason' => 'Penugasan uji', ...$extra]);

        return $location;
    }

    private function capture(string $token, string $action = 'check-in', array $extra = []): array
    {
        $challenge = $this->withToken($token)->postJson('/api/v1/attendance/challenges', ['device_id' => 'iphone-test', 'action' => $action])->assertOk()->json();

        return ['latitude' => -7.0, 'longitude' => 110.4, 'accuracy_m' => 5, 'captured_at' => now()->toIso8601String(), 'device_id' => 'iphone-test', 'challenge_id' => $challenge['challenge_id'], 'face_capture' => 'provider-capture', ...$extra];
    }

    private function face(bool $matched = true, bool $live = true): void
    {
        config(['hadir.face_url' => 'https://face.test', 'hadir.face_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['https://face.test/verify' => fn ($request) => Http::response(['matched' => $matched, 'liveness_passed' => $live, 'challenge' => $request['challenge'], 'verification_id' => 'verify-test'])]);
    }

    public function test_attendance_challenge_returns_issued_time_matching_the_stored_confirmation(): void
    {
        [, , , $token] = $this->staff();

        $challenge = $this->withToken($token)->postJson('/api/v1/attendance/challenges', [
            'device_id' => 'iphone-test', 'action' => 'check-out',
        ])->assertOk()->assertJsonPath('issued_at', '2026-11-30T00:55:00+00:00');

        $this->assertDatabaseHas('attendance_challenges', [
            'id' => $challenge->json('challenge_id'), 'created_at' => '2026-11-30 00:55:00',
        ]);
    }

    public function test_api_requires_authentication_401(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_employee_directory_filters_active_staff_and_serves_only_directory_photos(): void
    {
        [, , , $token] = $this->staff();
        Storage::fake('local');
        $office = Office::factory()->create(['name' => 'Kantor Semarang']);
        $staff = Employee::factory()->create(['office_id' => $office->id, 'name' => 'Nadia Putri', 'position' => 'Analis']);
        Employee::factory()->create(['office_id' => $office->id, 'name' => 'Nadia Lain', 'position' => 'Kasir']);
        $inactive = Employee::factory()->create(['office_id' => $office->id, 'name' => 'Nadia Nonaktif', 'position' => 'Analis', 'active' => false]);
        Storage::disk('local')->put('employee-photos/'.$staff->id.'.jpg', UploadedFile::fake()->image('portrait.jpg')->getContent());

        $this->getJson('/api/v1/directory/employees')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/directory/employees?office_id='.$office->id.'&position=Analis&q=Nadia')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $staff->id)
            ->assertJsonPath('data.0.nip', $staff->nip)->assertJsonPath('data.0.office_name', 'Kantor Semarang')
            ->assertJsonMissingPath('data.0.email')->assertJsonMissingPath('data.0.user_id');
        $this->getJson('/api/v1/directory/filters')->assertOk()->assertJsonFragment(['name' => 'Kantor Semarang'])->assertJsonFragment(['Analis']);
        $this->get('/api/v1/directory/employees/'.$staff->id.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson('/api/v1/directory/employees/'.$inactive->id.'/photo')->assertNotFound();
    }

    public function test_mobile_directory_filters_branch_cash_office_and_head_office_work_unit(): void
    {
        [, , , $token] = $this->staff();
        $branch = DB::table('branches')->insertGetId(['code' => '991', 'name' => 'Cabang Uji']);
        $main = Office::factory()->create(['branch_id' => $branch, 'type' => 'KC']);
        $cash = Office::factory()->create(['branch_id' => $branch, 'type' => 'KK']);
        $head = Office::factory()->create(['type' => 'KP', 'code' => '000000', 'name' => 'Kantor Pusat Uji']);
        $first = Employee::factory()->create(['office_id' => $main->id]);
        $second = Employee::factory()->create(['office_id' => $cash->id]);
        $third = Employee::factory()->create(['office_id' => $head->id, 'work_unit' => 'Divisi TI']);
        Employee::factory()->create(['office_id' => $head->id, 'work_unit' => 'Divisi Lain']);

        $this->withToken($token)->getJson('/api/v1/directory/filters')->assertOk()
            ->assertJsonFragment(['id' => $branch, 'code' => '991', 'name' => 'Cabang Uji'])
            ->assertJsonFragment(['id' => -$head->id, 'code' => '000000', 'name' => 'Kantor Pusat Uji'])
            ->assertJsonPath('work_units', fn (array $units): bool => in_array('Divisi TI', $units, true));
        $url = '/api/v1/directory/employees?branch_id='.$branch;
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $first->id])->assertJsonFragment(['id' => $second->id]);
        $this->getJson($url.'&office_id='.$cash->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);
        $this->getJson('/api/v1/directory/employees?'.http_build_query(['branch_id' => -$head->id, 'work_unit' => 'Divisi TI']))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $third->id);
        $this->getJson($url.'&office_id='.$head->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_mobile_calendar_marks_verified_collective_leave(): void
    {
        [, , , $token] = $this->staff();

        $holidays = $this->withToken($token)->getJson('/api/v1/calendar')->assertOk()->json('data');

        $this->assertSame('Cuti bersama nasional', collect($holidays)->firstWhere('date', '2026-12-24')['name']);
    }

    public function test_mobile_attendance_period_uses_the_shared_cutoff_and_rolls_to_next_year(): void
    {
        [, $user] = $this->staff();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 08:00:00', 'Asia/Jakarta'));
        $token = $user->createToken('cutoff-test', ['mobile'], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/attendance/period')
            ->assertOk()->assertJsonPath('data.period_month', '2027-01')
            ->assertJsonPath('data.from', '2026-12-21')->assertJsonPath('data.to', '2027-01-20');
        $this->getJson('/api/v1/attendance/period?period_month=2026-12')
            ->assertOk()->assertJsonPath('data.from', '2026-11-21')->assertJsonPath('data.to', '2026-12-20');
        $this->getJson('/api/v1/attendance/period?period_month=2026-13')->assertUnprocessable();
    }

    public function test_attendance_summary_separates_missing_times_and_excludes_approved_leave_and_future_dates(): void
    {
        [$employee, , $approver, $token] = $this->staff();
        $shift = Shift::sole();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00', 'Asia/Jakarta'));
        $employee->update(['created_at' => '2026-11-01 00:00:00']);
        foreach (['24', '25', '26', '27'] as $day) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-11-'.$day]);
        }
        EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $approver->id, 'type' => 'izin', 'status' => 'approved',
            'start_date' => '2026-11-25', 'end_date' => '2026-11-25', 'duration' => 1, 'reason' => 'Izin disetujui']);
        EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $approver->id, 'type' => 'cuti', 'status' => 'approved',
            'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 1, 'reason' => 'Pemulihan', 'details' => ['leave_type_name' => 'Sakit Dengan Surat Dokter']]);
        foreach ([
            ['work_date' => '2026-11-25', 'check_in_at' => '2026-11-25 01:00:00'],
            ['work_date' => '2026-11-26', 'check_in_at' => '2026-11-26 01:01:00', 'check_out_at' => '2026-11-26 09:00:00', 'late_minutes' => 1, 'early_minutes' => 60],
            ['work_date' => '2026-11-27', 'check_in_at' => '2026-11-27 01:00:00'],
            ['work_date' => '2026-11-28', 'check_in_at' => '2026-11-28 01:01:00', 'check_out_at' => '2026-11-28 09:00:00', 'late_minutes' => 1, 'early_minutes' => 60],
        ] as $record) {
            AttendanceSession::create(['employee_id' => $employee->id, 'status' => 'hadir', 'employee_snapshot' => ['office_id' => $employee->office_id], 'schedule_snapshot' => [], ...$record]);
        }

        $this->withToken($token)->getJson('/api/v1/attendance/summary?from=2026-11-01&to=2026-11-30')->assertOk()->assertExactJson([
            'data' => ['absent' => 1, 'late_clock_in' => 1, 'early_clock_out' => 1, 'no_clock_in' => 0, 'no_clock_out' => 1],
        ]);
        $this->getJson('/api/v1/attendance/summary?from=2026-11-01&to=2026-11-30&include_dates=1')->assertOk()
            ->assertJsonPath('dates.absent', ['2026-11-24'])
            ->assertJsonPath('dates.late_clock_in', ['2026-11-26'])
            ->assertJsonPath('dates.early_clock_out', ['2026-11-26'])
            ->assertJsonPath('dates.no_clock_in', [])
            ->assertJsonPath('dates.no_clock_out', ['2026-11-27'])
            ->assertJsonPath('day_statuses.2026-11-24', 'absent')
            ->assertJsonPath('day_statuses.2026-11-25', 'izin')
            ->assertJsonPath('day_statuses.2026-11-27', 'attendance_days')
            ->assertJsonPath('day_statuses.2026-11-28', 'off_schedule')
            ->assertJsonPath('day_statuses.2026-11-30', 'sakit')
            ->assertJsonPath('day_requests.2026-11-30', ['label' => 'Sakit Dengan Surat Dokter', 'reason' => 'Pemulihan'])
            ->assertJsonMissingPath('day_requests.2026-11-24');
        $recap = app(ReportService::class)->attendanceRecap($approver, ['from' => '2026-11-01', 'to' => '2026-11-30', 'employee_id' => $employee->id])->sole();
        $this->assertSame(1, $recap['sakit']);
        $this->assertSame(0, $recap['cuti']);
        $this->assertDatabaseHas('employee_requests', ['employee_id' => $employee->id, 'type' => 'cuti', 'reason' => 'Pemulihan']);
        $this->assertSame(
            ['absent' => 1, 'late_clock_in' => 1, 'early_clock_out' => 1, 'no_clock_in' => 0, 'no_clock_out' => 1],
            array_intersect_key($recap, array_flip(['absent', 'late_clock_in', 'early_clock_out', 'no_clock_in', 'no_clock_out'])),
        );
        $this->getJson('/api/v1/attendance/summary?from=2026-12-01&to=2026-12-31')->assertOk()->assertJsonPath('data.absent', 0);
    }

    public function test_mobile_absent_matches_recap_for_both_ends_of_the_cutoff_period(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 08:00:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0]);
        foreach ([
            '2026-11-20', '2026-11-21', '2026-11-23', '2026-11-24', '2026-11-25',
            '2026-11-26', '2026-11-27', '2026-12-19', '2026-12-20', '2026-12-21',
        ] as $date) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => $date]);
        }
        AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-11-27',
            'status' => 'hadir', 'check_out_at' => '2026-11-27 09:00:00',
            'employee_snapshot' => ['office_id' => $employee->office_id], 'schedule_snapshot' => [],
        ]);
        EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'izin', 'status' => 'approved', 'duration' => 1, 'reason' => 'Pengujian cutoff',
            'start_date' => '2026-12-19', 'end_date' => '2026-12-19',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-22 08:00:00', 'Asia/Jakarta'));
        $token = User::findOrFail($employee->user_id)->createToken('history cutoff', ['mobile'], now()->addDay())->plainTextToken;
        $period = $this->withToken($token)->getJson('/api/v1/attendance/period?period_month=2026-12')->assertOk()
            ->assertJsonPath('data.from', '2026-11-21')->assertJsonPath('data.to', '2026-12-20')->json('data');
        $this->getJson('/api/v1/attendance/summary?'.http_build_query([
            'from' => $period['from'], 'to' => $period['to'], 'include_dates' => 1,
        ]))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.absent', 6)
            ->assertJsonPath('dates.absent', ['2026-11-21', '2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-12-20'])
            ->assertJsonPath('data.no_clock_in', 1)
            ->assertJsonPath('dates.no_clock_in', ['2026-11-27'])
            ->assertJsonPath('day_statuses.2026-12-19', 'izin')
            ->assertJsonPath('day_statuses.2026-11-22', 'off_schedule')
            ->assertJsonMissingPath('day_statuses.2026-11-20')
            ->assertJsonMissingPath('day_statuses.2026-12-21');

        $recap = app(ReportService::class)->attendanceRecap($admin, [
            ...$period, 'view' => 'recap', 'employee_id' => $employee->id,
        ])->sole();
        $this->assertSame(6, $recap['absent']);
        $this->assertSame(1, $recap['no_clock_in']);
    }

    public function test_cutoff_summary_and_history_use_saturday_hours_from_the_work_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 08:00:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $shift = Shift::create([
            'name' => 'Senin sampai Sabtu', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0,
            'weekdays' => [1, 2, 3, 4, 5, 6],
            'daily_times' => [6 => ['start_time' => '07:45', 'end_time' => '12:00', 'grace_minutes' => 0]],
        ]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        foreach ([
            ['work_date' => '2026-11-28', 'check_in_at' => '2026-11-28 00:39:00', 'check_out_at' => null],
            ['work_date' => '2026-11-29', 'check_in_at' => '2026-11-29 00:45:00', 'check_out_at' => null],
            ['work_date' => '2026-12-05', 'check_in_at' => '2026-12-05 00:50:00', 'check_out_at' => '2026-12-05 04:50:00'],
        ] as $record) {
            AttendanceSession::create([
                'employee_id' => $employee->id, 'status' => 'hadir', 'late_minutes' => 0, 'early_minutes' => 0,
                'employee_snapshot' => ['office_id' => $employee->office_id],
                'schedule_snapshot' => ['end' => $record['work_date'].'T09:00:00Z'],
                ...$record,
            ]);
        }
        DB::table('holidays')->insert(['date' => '2026-12-12', 'name' => 'Libur uji']);
        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:30:00', 'Asia/Jakarta'));
        $token = User::findOrFail($employee->user_id)->createToken('history schedule', ['mobile'], now()->addDay())->plainTextToken;
        $range = 'from=2026-11-21&to=2026-12-20';

        $this->withToken($token)->getJson('/api/v1/attendance/summary?'.$range.'&include_dates=1')->assertOk()
            ->assertJsonPath('data.no_clock_out', 1)->assertJsonPath('dates.no_clock_out', ['2026-11-28'])
            ->assertJsonPath('dates.late_clock_in', ['2026-12-05'])
            ->assertJsonPath('dates.early_clock_out', ['2026-12-05'])
            ->assertJsonPath('day_statuses.2026-11-29', 'off_schedule')
            ->assertJsonPath('day_statuses.2026-12-12', 'off_schedule')
            ->assertJsonPath('day_statuses.2026-12-19', 'unrecorded');
        $this->getJson('/api/v1/attendance/history?'.$range)->assertOk()
            ->assertJsonPath('data.0.work_date', '2026-12-05')
            ->assertJsonPath('data.0.late_minutes', 5)
            ->assertJsonPath('data.0.early_minutes', 10);
        $this->assertDatabaseHas('attendance_sessions', ['employee_id' => $employee->id, 'work_date' => '2026-12-05', 'late_minutes' => 0, 'early_minutes' => 0]);
    }

    public function test_sql_import_preserves_codes_and_office_structure(): void
    {
        $this->seed(OfficeSeeder::class);
        $this->seed(OfficeSeeder::class);

        $this->assertDatabaseCount('branches', 28);
        $this->assertDatabaseCount('offices', 139);
        $this->assertDatabaseHas('offices', ['code' => '000000', 'type' => 'KP']);
        $this->assertDatabaseHas('offices', ['code' => '002001', 'active' => false]);
        $this->assertDatabaseCount('attendance_locations', 0);
    }

    public static function locationCounts(): array
    {
        return ['one' => [1], 'two' => [2], 'three' => [3]];
    }

    #[DataProvider('locationCounts')]
    public function test_check_in_accepts_last_of_multiple_assigned_locations(int $count): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        for ($i = 1; $i < $count; $i++) {
            $this->location($employee, $admin, -7.0 - $i);
        }
        $target = $this->location($employee, $admin);
        $this->face();
        $payload = $this->capture($token);

        $response = $this->withToken($token)->withHeader('Idempotency-Key', 'entry-1')->postJson('/api/v1/attendance/check-in', $payload)->assertOk()->assertJsonPath('matched_location.id', $target->id)->assertJsonPath('status', 'hadir');

        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseHas('attendance_events', ['attendance_location_id' => $target->id, 'action' => 'check-in']);
        Http::assertSentCount(1);
    }

    public function test_retry_is_idempotent_and_different_payload_is_409(): void
    {
        [$e, $u, $a, $token] = $this->staff();
        $this->location($e, $a);
        $this->face();
        $payload = $this->capture($token);
        $first = $this->withToken($token)->withHeader('Idempotency-Key', 'retry')->postJson('/api/v1/attendance/check-in', $payload)->assertOk()->json();

        $this->withToken($token)->withHeader('Idempotency-Key', 'retry')->postJson('/api/v1/attendance/check-in', $payload)->assertOk()->assertJsonPath('transaction_id', $first['transaction_id']);
        $this->withToken($token)->withHeader('Idempotency-Key', 'retry')->postJson('/api/v1/attendance/check-in', [...$payload, 'accuracy_m' => 6])->assertConflict()->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        $this->assertDatabaseCount('attendance_events', 1);
        Http::assertSentCount(1);
    }

    public function test_photo_matching_uses_private_registration_and_reports_each_action_score(): void
    {
        [$employee, , $admin, $token] = $this->staff();
        $this->location($employee, $admin);
        Storage::fake('local');
        Http::preventStrayRequests();
        DB::table('face_enrollments')->where('employee_id', $employee->id)->delete();
        $reference = "\xFF\xD8reference";
        $path = 'face-registrations/reference.enc';
        Storage::disk('local')->put($path, Crypt::encryptString(base64_encode($reference)));
        DB::table('face_registration_photos')->insert(['employee_id' => $employee->id, 'encrypted_path' => $path,
            'device_id' => 'iphone-test', 'platform' => 'ios', 'consent_accepted_at' => now()]);

        $matcher = $this->mock(FacePhotoMatcher::class);
        $matcher->shouldReceive('available')->andReturn(true);
        $transactions = [];
        $selfie = base64_encode(UploadedFile::fake()->image('selfie.jpg', 720, 960)->getContent());
        foreach (['check-in' => 68.4, 'check-out' => 97.2] as $action => $score) {
            $matcher->shouldReceive('verify')->once()->with($reference, $selfie)
                ->andReturn(['matched' => true, 'liveness_passed' => null, 'similarity_percent' => $score]);
            $payload = $this->capture($token, $action, ['face_capture' => $selfie]);
            $transactions[$action] = $this->withHeader('Idempotency-Key', $action)->postJson('/api/v1/attendance/'.$action, $payload)->assertOk()->json('transaction_id');
        }

        $evidenceUrl = '/api/v1/attendance/history/'.AttendanceSession::sole()->id.'/evidence';
        $photoUrl = '/api/v1/attendance/transactions/'.$transactions['check-in'].'/photo';
        $this->getJson($evidenceUrl)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'check-in')->assertJsonPath('data.0.photo_available', true)
            ->assertJsonPath('data.1.action', 'check-out')->assertJsonPath('data.1.photo_available', true)
            ->assertJsonPath('data.0.latitude', fn ($value) => (float) $value === -7.0)
            ->assertJsonPath('data.0.longitude', fn ($value) => (float) $value === 110.4);
        $photo = $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $photo->headers->get('Cache-Control'));
        $this->assertSame([360, 480], array_slice(getimagesizefromstring($photo->getContent()), 0, 2));
        $this->assertDatabaseCount('attendance_event_photos', 2);
        $ciphertext = DB::table('attendance_event_photos')->where('attendance_event_id', $transactions['check-in'])->value('encrypted_photo');
        $this->assertSame($photo->getContent(), Crypt::decryptString($ciphertext));

        $other = Employee::factory()->create();
        auth()->forgetGuards();
        $this->withToken(User::findOrFail($other->user_id)->createToken('other')->plainTextToken)->getJson($evidenceUrl)->assertNotFound();
        $this->getJson($photoUrl)->assertNotFound();

        auth()->forgetGuards();
        $this->withHeader('Authorization', '')->actingAs($admin)
            ->get('/admin/attendance?from=2026-11-30&to=2026-11-30')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.check_in_similarity_percent', 68.4)
                ->where('data.rows.data.0.check_out_similarity_percent', 97.2));
    }

    public static function invalidLocations(): array
    {
        return ['other office without assignment' => ['unassigned', 'LOCATION_NOT_ALLOWED'], 'inactive' => ['inactive', 'LOCATION_NOT_ALLOWED'], 'expired' => ['expired', 'LOCATION_NOT_ALLOWED'], 'wrong radius' => ['outside', 'OUTSIDE_RADIUS'], 'approximate position outside radius' => ['accuracy', 'OUTSIDE_RADIUS'], 'old GPS' => ['old', 'LOCATION_EXPIRED'], 'entry denied' => ['denied', 'LOCATION_NOT_ALLOWED'], 'mocked GPS' => ['mocked', 'GPS_MOCKED'], 'zero accuracy' => ['zero_accuracy', 'GPS_INACCURATE'], 'GPS before challenge' => ['before_challenge', 'LOCATION_EXPIRED'], 'future GPS' => ['future', 'LOCATION_EXPIRED']];
    }

    #[DataProvider('invalidLocations')]
    public function test_rejects_invalid_location_without_creating_session(string $case, string $code): void
    {
        [$e, $u, $a, $token] = $this->staff();
        $location = $this->location($e, $a);
        if (in_array($case, ['unassigned', 'expired'], true)) {
            $location->update(['office_id' => Office::factory()->create()->id]);
        }
        if ($case === 'unassigned') {
            LocationAssignment::query()->delete();
        }
        if ($case === 'inactive') {
            $location->update(['active' => false]);
        }
        if ($case === 'expired') {
            LocationAssignment::query()->update(['valid_until' => '2026-11-29']);
        }
        if ($case === 'denied') {
            LocationAssignment::query()->update(['allow_check_in' => false]);
        }
        $payload = $this->capture($token, 'check-in', match ($case) {
            'outside' => ['latitude' => -8], 'accuracy' => ['latitude' => -8, 'accuracy_m' => 51], 'old' => ['captured_at' => now()->subSeconds(31)->toIso8601String()],
            'mocked' => ['is_mocked' => true], 'zero_accuracy' => ['accuracy_m' => 0],
            'before_challenge' => ['captured_at' => now()->subSeconds(20)->toIso8601String()],
            'future' => ['captured_at' => now()->addSeconds(11)->toIso8601String()], default => []
        });

        $this->withToken($token)->withHeader('Idempotency-Key', 'bad')->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public static function invalidCheckoutLocations(): array
    {
        return [
            'moved outside office' => [['latitude' => -8], 'OUTSIDE_RADIUS'],
            'cached coordinates' => [['age_seconds' => 31], 'LOCATION_EXPIRED'],
            'approximate coordinates outside radius' => [['latitude' => -8, 'accuracy_m' => 80], 'OUTSIDE_RADIUS'],
            'simulated coordinates' => [['is_mocked' => true], 'GPS_MOCKED'],
        ];
    }

    #[DataProvider('invalidCheckoutLocations')]
    public function test_invalid_checkout_fix_does_not_change_existing_attendance(array $extra, string $code): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $this->location($employee, $admin);
        $this->face();
        $this->withToken($token)->withHeader('Idempotency-Key', 'valid-entry')
            ->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();
        $before = AttendanceSession::where('employee_id', $employee->id)->firstOrFail();
        $payload = $this->capture($token, 'check-out');
        if (isset($extra['age_seconds'])) {
            $extra = ['captured_at' => now()->subSeconds($extra['age_seconds'])->toIso8601String()];
        }

        $this->withToken($token)->withHeader('Idempotency-Key', 'invalid-exit')
            ->postJson('/api/v1/attendance/check-out', [...$payload, ...$extra])
            ->assertUnprocessable()->assertJsonPath('error.code', $code);

        $this->assertDatabaseCount('attendance_events', 1);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $before->id, 'check_in_at' => $before->getRawOriginal('check_in_at'), 'check_out_at' => null, 'early_minutes' => 0]);
        $this->assertDatabaseHas('attendance_challenges', ['id' => $payload['challenge_id'], 'used_at' => null]);
        Http::assertSentCount(1);
    }

    public function test_clock_in_and_out_follow_the_configured_radius_without_an_accuracy_ceiling(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $this->location($employee, $admin)->update(['radius_m' => 93]);
        $this->face();
        foreach (['check-in', 'check-out'] as $action) {
            $payload = $this->capture($token, $action, ['latitude' => -7.0007, 'accuracy_m' => 1000]);
            $this->withToken($token)->withHeader('Idempotency-Key', 'radius-'.$action)
                ->postJson('/api/v1/attendance/'.$action, $payload)->assertOk();
        }
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseHas('attendance_events', ['action' => 'check-in', 'accuracy_m' => 1000]);
        $this->assertDatabaseHas('attendance_events', ['action' => 'check-out', 'accuracy_m' => 1000]);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'event_type' => 'attendance.check-in']);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'event_type' => 'attendance.check-out']);
    }

    public function test_accuracy_never_expands_the_radius_configured_by_the_admin(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $this->location($employee, $admin)->update(['radius_m' => 93]);
        $payload = $this->capture($token, 'check-in', ['latitude' => -7.0009, 'accuracy_m' => 1000]);
        $this->withToken($token)->withHeader('Idempotency-Key', 'outside-configured-radius')
            ->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', 'OUTSIDE_RADIUS');
        $this->assertDatabaseCount('attendance_events', 0);
    }

    public function test_overlapping_radii_choose_nearest_allowed_location(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        AttendanceLocation::factory()->create(['latitude' => -7, 'longitude' => 110.4]);
        $this->location($e, $a, -7.0005);
        $nearest = $this->location($e, $a, -7.0001);
        $this->face();

        $this->withToken($token)->withHeader('Idempotency-Key', 'nearest')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk()->assertJsonPath('matched_location.id', $nearest->id);

        Http::assertSentCount(1);
    }

    public function test_checkout_can_use_different_allowed_location_and_preserves_snapshot(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $first = $this->location($e, $a);
        $second = $this->location($e, $a, -7.01);
        $this->face();
        $this->withToken($token)->withHeader('Idempotency-Key', 'entry')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();
        $first->update(['name' => 'Nama baru', 'radius_m' => 50]);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 17:05:00', 'Asia/Jakarta'));

        $this->withToken($token)->withHeader('Idempotency-Key', 'exit')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out', ['latitude' => -7.01]))->assertOk()->assertJsonPath('matched_location.id', $second->id);

        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertSame(100, AttendanceEvent::first()->location_snapshot['radius_m']);
        Http::assertSentCount(2);
    }

    public static function faceFailures(): array
    {
        return ['mismatch' => [false, true, 'FACE_MISMATCH'], 'spoof' => [true, false, 'LIVENESS_FAILED']];
    }

    #[DataProvider('faceFailures')]
    public function test_failed_face_consumes_challenge_and_creates_no_attendance(bool $matched, bool $live, string $code): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $this->face($matched, $live);
        $payload = $this->capture($token);

        $this->withToken($token)->withHeader('Idempotency-Key', 'face')->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', $code);
        $this->withToken($token)->withHeader('Idempotency-Key', 'face-retry')->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', 'CHALLENGE_EXPIRED');

        $this->assertDatabaseCount('attendance_sessions', 0);
        $this->assertDatabaseHas('face_verification_attempts', ['outcome' => $code]);
        Http::assertSentCount(1);
    }

    public function test_unconfigured_face_provider_fails_closed_503(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        config(['hadir.face_url' => null]);

        $this->withToken($token)->withHeader('Idempotency-Key', 'unconfigured')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertStatus(503)->assertJsonPath('error.code', 'FACE_PROVIDER_UNAVAILABLE');

        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_overnight_shift_uses_previous_work_date(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $this->face();
        Shift::query()->update(['start_time' => '22:00', 'end_time' => '06:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 00:15:00', 'Asia/Jakarta'));

        $this->withToken($token)->withHeader('Idempotency-Key', 'night')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk()->assertJsonPath('attendance_session.work_date', '2026-11-30');

        $this->travelTo(CarbonImmutable::parse('2026-12-01 04:00:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'night-early-exit')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.early_minutes', 120);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 06:10:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'night-final-exit')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-11-30')->assertJsonPath('attendance_session.early_minutes', 0);

        Http::assertSentCount(3);
    }

    public function test_selected_position_can_clock_in_on_a_holiday_and_clock_out_the_next_morning(): void
    {
        [$employee, $user, $admin] = $this->staff();
        $employee->update(['position' => 'Satpam']);
        $this->location($employee, $admin);
        $this->face();
        DB::table('holidays')->insert(['date' => '2026-12-05', 'name' => 'Libur internal']);

        $this->actingAs($admin)->from('/admin/schedules')->put('/admin/schedules/flexible-positions', ['positions' => ['satpam']])
            ->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();
        $this->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page
            ->where('data.flexiblePositions.selected', ['satpam'])
            ->where('data.flexiblePositions.options.0.label', 'Satpam'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'schedule.flexible_positions', 'subject' => '2026-11-30']);

        $this->travelTo(CarbonImmutable::parse('2026-12-05 21:00:00', 'Asia/Jakarta'));
        auth()->forgetGuards();
        $token = $user->createToken('holiday shift', ['mobile'], now()->addDay())->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/me/schedule?from=2026-12-05&to=2026-12-06')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.flexible', true);
        $this->withHeader('Idempotency-Key', 'flex-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-12-05')
            ->assertJsonPath('attendance_session.status', 'hadir')->assertJsonPath('attendance_session.late_minutes', 0);

        $this->travelTo(CarbonImmutable::parse('2026-12-06 05:00:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'flex-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-12-05')->assertJsonPath('attendance_session.early_minutes', 0);
        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->getJson('/api/v1/attendance/summary?from=2026-12-04&to=2026-12-06')
            ->assertOk()->assertJsonPath('data.absent', 0)->assertJsonPath('data.no_clock_in', 0);
    }

    public function test_satpam_closes_the_previous_shift_before_starting_a_new_one(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $employee->update(['position' => 'Satpam']);
        $this->location($employee, $admin);
        $this->face();
        DB::table('flexible_attendance_rules')->insert(['effective_from' => '2026-11-30', 'positions' => '{"satpam":[1]}']);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 21:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'satpam-night-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-11-30');
        $previous = AttendanceSession::sole();
        AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-01', 'status' => 'hadir',
            'schedule_snapshot' => [...$previous->schedule_snapshot, 'work_date' => '2026-12-01'],
            'employee_snapshot' => $previous->employee_snapshot,
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 07:00', 'Asia/Jakarta'));
        $token = $user->createToken('next morning', ['mobile'], now()->addDay())->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/schedule?from=2026-12-01&to=2026-12-01')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('active_overnight_shift.work_date', '2026-11-30');
        $this->withHeader('Idempotency-Key', 'satpam-block-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertJsonPath('error.code', 'PREVIOUS_SHIFT_OPEN');
        $this->withHeader('Idempotency-Key', 'satpam-night-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-11-30');
        $this->assertSame('07:00', $previous->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertDatabaseHas('attendance_sessions', ['employee_id' => $employee->id, 'work_date' => '2026-12-01', 'check_in_at' => null, 'check_out_at' => null]);
        $this->getJson('/api/v1/me/schedule?from=2026-12-01&to=2026-12-01')->assertJsonPath('active_overnight_shift', null);
    }

    public function test_satpam_uses_correction_when_the_previous_shift_exceeds_24_hours(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $employee->update(['position' => 'Satpam']);
        $this->location($employee, $admin);
        $this->face();
        DB::table('flexible_attendance_rules')->insert(['effective_from' => '2026-11-30', 'positions' => '["satpam"]']);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 21:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'satpam-unclosed')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();
        $filters = ['from' => '2026-11-30', 'to' => '2026-12-01'];
        $this->travelTo(CarbonImmutable::parse('2026-12-01 20:59', 'Asia/Jakarta'));
        $this->assertSame(0, app(ReportService::class)->attendanceSummary($admin, $filters)['no_clock_out']);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 21:01', 'Asia/Jakarta'));
        $token = $user->createToken('expired shift', ['mobile'], now()->addDay())->plainTextToken;
        auth()->forgetGuards();
        $this->withHeader('Idempotency-Key', 'satpam-expired-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertJsonPath('error.code', 'PREVIOUS_SHIFT_EXPIRED');
        $this->assertNull(AttendanceSession::sole()->check_out_at);
        $this->assertSame(1, app(ReportService::class)->attendanceSummary($admin, $filters)['no_clock_out']);
        $this->withHeader('Idempotency-Key', 'satpam-next-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-12-01');
    }

    public function test_custom_schedule_allows_overnight_checkout_for_an_explicitly_selected_employee(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $employee->update(['position' => 'Sopir']);
        $this->location($employee, $admin);
        $this->face();
        $this->actingAs($admin)->post(route('schedules.custom.store'), [
            'name' => 'Jadwal malam', 'employee_ids' => [$employee->id], 'from' => '2026-11-30', 'to' => '2026-11-30',
            'overnight_checkout' => true,
            'days' => [['weekday' => 1, 'start_time' => '21:00', 'end_time' => '23:00', 'grace_minutes' => 0]],
        ])->assertSessionHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 21:00', 'Asia/Jakarta'));
        auth()->forgetGuards();
        $this->withHeader('Idempotency-Key', 'custom-overnight-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.schedule_snapshot.overnight_checkout', true);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 07:00', 'Asia/Jakarta'));
        $token = $user->createToken('custom next morning', ['mobile'], now()->addDay())->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/schedule?from=2026-12-01&to=2026-12-01')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('active_overnight_shift.work_date', '2026-11-30');
        $this->withHeader('Idempotency-Key', 'custom-overnight-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.work_date', '2026-11-30');
        $this->assertSame('07:00', AttendanceSession::sole()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
    }

    public function test_satpam_can_disable_overnight_checkout_without_disabling_flexible_hours(): void
    {
        [$employee, $user, $admin, $token] = $this->staff();
        $employee->update(['position' => 'Satpam']);
        $this->location($employee, $admin);
        $this->face();
        $this->actingAs($admin)->put(route('schedules.flexible-positions.update'), [
            'rules' => [['position' => 'satpam', 'weekdays' => [1, 2], 'overnight_checkout' => false]],
        ])->assertSessionHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 21:00', 'Asia/Jakarta'));
        auth()->forgetGuards();
        $this->withHeader('Idempotency-Key', 'satpam-disabled-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.schedule_snapshot.flexible', true)
            ->assertJsonPath('attendance_session.schedule_snapshot.overnight_checkout', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-01 07:00', 'Asia/Jakarta'));
        $token = $user->createToken('satpam morning', ['mobile'], now()->addDay())->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/schedule?from=2026-12-01&to=2026-12-01')
            ->assertOk()->assertJsonPath('data.0.flexible', true)->assertJsonPath('active_overnight_shift', null);
        $this->withHeader('Idempotency-Key', 'satpam-disabled-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertJsonPath('error.code', 'PREVIOUS_SHIFT_OVERNIGHT_DISABLED');
        $this->assertNull(AttendanceSession::sole()->check_out_at);
    }

    public function test_other_flexible_positions_keep_their_existing_no_clock_out_rule(): void
    {
        [$employee, , $admin, $token] = $this->staff();
        $employee->update(['position' => 'Sopir']);
        $this->location($employee, $admin);
        $this->face();
        DB::table('flexible_attendance_rules')->insert(['effective_from' => '2026-11-30', 'positions' => '["sopir"]']);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 21:00', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'sopir-check-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 06:30', 'Asia/Jakarta'));
        $this->getJson('/api/v1/me/schedule?from=2026-12-01&to=2026-12-01')
            ->assertOk()->assertJsonPath('data.0.flexible', true)->assertJsonPath('active_overnight_shift', null);
        $this->assertSame(1, app(ReportService::class)->attendanceSummary($admin, ['from' => '2026-11-30', 'to' => '2026-12-01'])['no_clock_out']);
    }

    public function test_flexible_position_settings_validate_access_and_do_not_rewrite_past_rules(): void
    {
        [$employee, $user, $admin] = $this->staff();
        $employee->update(['position' => 'Satpam']);
        $other = Employee::factory()->create(['position' => 'Staf']);
        $calendar = app(WorkCalendarService::class);
        $calendar->activate($admin, Shift::sole());

        $this->actingAs($user)->put('/admin/schedules/flexible-positions', ['positions' => ['satpam']])->assertForbidden();
        $this->actingAs($admin)->from('/admin/schedules')->put('/admin/schedules/flexible-positions', ['positions' => ['jabatan-baru']])
            ->assertSessionHasErrors('positions.0');
        $this->put('/admin/schedules/flexible-positions', ['positions' => ['satpam']])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta'));

        $rows = app(ReportService::class)->attendanceRows($admin, ['from' => '2026-11-30', 'to' => '2026-11-30', 'status' => 'alpha']);
        $this->assertSame([$other->id], $rows->pluck('employee_id')->map(fn ($id) => (int) $id)->all());
        $this->put('/admin/schedules/flexible-positions', ['positions' => []])->assertSessionHasNoErrors();
        $schedules = $calendar->range($employee, '2026-11-30', '2026-12-01');
        $this->assertSame(['Absen 24 jam', 'Pagi'], array_column($schedules, 'name'));
    }

    public static function clockBoundaries(): array
    {
        return [
            'early entry and exit' => ['01:04:00', '15:30:00', 'hadir', 0, 30],
            'exact shift boundaries' => ['07:45:00', '16:00:00', 'hadir', 0, 0],
            'one second after start' => ['07:45:01', '15:59:59', 'hadir', 0, 1],
            'last second of starting minute' => ['07:45:59', '16:00:00', 'hadir', 0, 0],
            'first late minute' => ['07:46:00', '16:00:00', 'terlambat', 1, 0],
            'seconds do not add another late minute' => ['07:46:59', '16:00:00', 'terlambat', 1, 0],
            'second late minute' => ['07:47:00', '16:00:00', 'terlambat', 2, 0],
            'last second of grace minute' => ['07:50:59', '16:00:00', 'hadir', 0, 0, 5],
            'first late minute after grace' => ['07:51:00', '16:00:00', 'terlambat', 1, 0, 5],
        ];
    }

    #[DataProvider('clockBoundaries')]
    public function test_attendance_uses_start_and_end_as_status_boundaries(string $entry, string $exit, string $status, int $late, int $early, int $grace = 0): void
    {
        [$employee, , $admin, $token] = $this->staff();
        Shift::query()->update(['start_time' => '07:45:00', 'end_time' => '16:00:00', 'grace_minutes' => $grace]);
        $this->location($employee, $admin);
        $this->face();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 '.$entry, 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'boundary-in')->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('attendance_session.status', $status);
        $this->assertSame($entry, AttendanceSession::sole()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i:s'));

        $this->travelTo(CarbonImmutable::parse('2026-11-30 '.$exit, 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'boundary-out')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))->assertOk();

        $this->getJson('/api/v1/attendance/history?from=2026-11-30&to=2026-11-30')->assertOk()
            ->assertJsonPath('data.0.late_minutes', $late)->assertJsonPath('data.0.early_minutes', $early);
    }

    public function test_employee_cannot_manage_offices_or_read_other_history(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $other = Employee::factory()->create();
        $this->actingAs($u)->post('/admin/locations', ['office_id' => $e->office_id])->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/attendance/history')->assertOk()->assertJsonPath('total', 0);
        $this->withToken($token)->getJson('/api/v1/attendance/transactions/999')->assertNotFound();
    }

    public function test_approval_debits_leave_once_and_rejects_double_decision_409(): void
    {
        [$e,$u,$admin,$token] = $this->staff();
        DB::table('leave_balances')->insert(['employee_id' => $e->id, 'year' => 2026, 'days' => 10]);
        $request = EmployeeRequest::create(['employee_id' => $e->id, 'office_id' => $e->office_id, 'approver_id' => $admin->id, 'type' => 'cuti', 'status' => 'submitted', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 1, 'reason' => 'Keperluan keluarga']);

        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect();
        $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertConflict();

        $this->assertDatabaseHas('leave_balances', ['employee_id' => $e->id, 'days' => 9]);
        $this->assertDatabaseCount('leave_ledger', 1);
        $this->assertDatabaseCount('approval_actions', 1);
    }

    public function test_insufficient_leave_balance_rolls_back_approval(): void
    {
        [$e,$u,$admin,$token] = $this->staff();
        DB::table('leave_balances')->insert(['employee_id' => $e->id, 'year' => 2026, 'days' => 1]);
        $request = EmployeeRequest::create(['employee_id' => $e->id, 'office_id' => $e->office_id, 'approver_id' => $admin->id, 'type' => 'cuti', 'status' => 'submitted', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 2, 'reason' => 'Uji saldo']);

        $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertUnprocessable()->assertJsonPath('error.code', 'LEAVE_BALANCE_INSUFFICIENT');

        $this->assertDatabaseHas('employee_requests', ['id' => $request->id, 'status' => 'submitted']);
        $this->assertDatabaseCount('approval_actions', 0);
    }

    public function test_approver_outside_assigned_scope_cannot_decide(): void
    {
        [$e,$u,$admin,$token] = $this->staff();
        $other = User::factory()->create(['role' => 'approver']);
        $request = EmployeeRequest::create(['employee_id' => $e->id, 'office_id' => $e->office_id, 'approver_id' => $other->id, 'type' => 'izin', 'status' => 'submitted', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 1, 'reason' => 'Uji cakupan']);

        $this->actingAs($other)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertForbidden();

        $this->assertDatabaseHas('employee_requests', ['id' => $request->id, 'status' => 'submitted']);
    }

    public function test_assignment_overlap_is_rejected_without_partial_bulk_write(): void
    {
        [$e,$u,$admin,$token] = $this->staff();
        $location = $this->location($e, $admin);

        $this->actingAs($admin)->post('/admin/location-assignments', ['employee_ids' => [$e->id], 'location_ids' => [$location->id], 'valid_from' => '2026-11-30', 'valid_until' => null, 'allow_check_in' => true, 'allow_check_out' => true, 'assignment_reason' => 'Duplikat'])->assertSessionHasErrors('location_ids');

        $this->assertDatabaseCount('employee_attendance_locations', 1);
    }

    public function test_simpeg_sync_is_atomic_and_preserves_assignment_history(): void
    {
        $office = Office::factory()->create();
        $other = Office::factory()->create();
        config(['hadir.simpeg_url' => 'https://simpeg.test/employees', 'hadir.simpeg_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['https://simpeg.test/employees' => Http::sequence()->push(['data' => [['id' => 'emp-1', 'nip' => '00123', 'nama' => 'Pegawai SIMPEG', 'kode_kantor_detail' => $office->code, 'aktif' => true]]])->push(['data' => [['id' => 'emp-1', 'nip' => '00123', 'nama' => 'Pegawai SIMPEG', 'kode_kantor_detail' => $other->code, 'aktif' => true]]])]);

        app(SimpegService::class)->sync();
        app(SimpegService::class)->sync();

        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseHas('employees', ['nip' => '00123', 'office_id' => $other->id]);
        $this->assertDatabaseCount('employee_assignments', 2);
        Http::assertSentCount(2);
    }

    public function test_admin_pages_render_with_real_empty_data(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withoutVite();
        $this->actingAs($admin)->get('/admin')->assertOk();
        foreach (['offices', 'employees', 'attendance', 'requests', 'claims', 'schedules', 'documents', 'reports', 'settings'] as $page) {
            $this->get('/admin/'.$page)->assertOk();
        }
    }

    public function test_export_and_dashboard_share_office_scope(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $this->face();
        $this->withToken($token)->withHeader('Idempotency-Key', 'entry')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();
        $head = User::factory()->create(['role' => 'kepala_cabang']);

        $this->actingAs($head)->get('/reports/export?from=2026-11-30&to=2026-11-30&format=csv')->assertOk()->assertDownload('kehadiran.csv');

        Http::assertSentCount(1);
    }

    public function test_expired_challenge_and_wrong_device_are_rejected(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $payload = $this->capture($token);
        $this->travel(3)->minutes();

        $this->withToken($token)->withHeader('Idempotency-Key', 'expired')->postJson('/api/v1/attendance/check-in', $payload)->assertUnprocessable()->assertJsonPath('error.code', 'CHALLENGE_EXPIRED');

        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_same_location_checkout_policy_is_enforced(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $this->location($e, $a, -7.01);
        $this->face();
        config(['hadir.same_checkout_location' => true]);
        $this->withToken($token)->withHeader('Idempotency-Key', 'entry')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();

        $this->withToken($token)->withHeader('Idempotency-Key', 'exit')->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out', ['latitude' => -7.01]))->assertUnprocessable()->assertJsonPath('error.code', 'LOCATION_NOT_ALLOWED');

        $this->assertDatabaseCount('attendance_events', 1);
        Http::assertSentCount(1);
    }

    public function test_repeated_attendance_preserves_first_entry_and_uses_last_exit_in_history_and_reports(): void
    {
        [$employee, , $admin, $token] = $this->staff();
        $this->location($employee, $admin);
        config(['hadir.face_url' => 'https://face.test', 'hadir.face_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['https://face.test/verify' => fn ($request) => Http::response([
            'matched' => true, 'liveness_passed' => true, 'challenge' => $request['challenge'],
            'similarity_percent' => (float) $request['capture'],
        ])]);

        $session = null;
        foreach ([['07:55', 'check-in', '90.5'], ['09:15', 'check-in', '70.2'], ['12:00', 'check-out', '72.2'], ['17:05', 'check-out', '98.1']] as $index => [$time, $action, $score]) {
            $this->travelTo(CarbonImmutable::parse('2026-11-30 '.$time, 'Asia/Jakarta'));
            $result = $this->withHeader('Idempotency-Key', 'attempt-'.$index)
                ->postJson('/api/v1/attendance/'.$action, $this->capture($token, $action, ['face_capture' => $score]))
                ->assertOk()->assertJsonPath('status', 'hadir');
            if ($time === '12:00') {
                $result->assertJsonPath('attendance_session.early_minutes', 300);
            }
            $session = $result->json('attendance_session');
        }

        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseCount('attendance_events', 4);
        $this->assertSame(0, $session['late_minutes']);
        $this->assertSame(0, $session['early_minutes']);
        $this->assertSame('07:55', AttendanceSession::sole()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('17:05', AttendanceSession::sole()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $evidence = $this->getJson('/api/v1/attendance/history/'.$session['id'].'/evidence')->assertOk()->json('data');
        $this->assertSame([true, false, false, true], array_column($evidence, 'effective'));
        $this->getJson('/api/v1/attendance/summary?from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertJsonPath('data.early_clock_out', 0)->assertJsonPath('data.late_clock_in', 0);
        Http::assertSentCount(4);

        auth()->forgetGuards();
        $this->withHeader('Authorization', '')->actingAs($admin)->get('/admin/attendance?from=2026-11-30&to=2026-11-30')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.check_in_similarity_percent', 90.5)
            ->where('data.rows.data.0.check_out_similarity_percent', 98.1));
    }

    public function test_saturday_repeated_checkout_after_noon_clears_early_exit(): void
    {
        [$employee, $user, $admin] = $this->staff();
        $token = $user->createToken('Saturday', ['mobile'], now()->addDays(10))->plainTextToken;
        $this->location($employee, $admin);
        $this->face();
        $shift = Shift::create([
            'name' => 'BKK harian', 'start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0,
            'weekdays' => [1, 2, 3, 4, 5, 6],
            'daily_times' => [6 => ['start_time' => '07:45', 'end_time' => '12:00', 'grace_minutes' => 0]],
        ]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        foreach ([['07:40', 'check-in', 0], ['11:00', 'check-out', 60], ['12:05', 'check-out', 0]] as $index => [$time, $action, $early]) {
            $this->travelTo(CarbonImmutable::parse('2026-12-05 '.$time, 'Asia/Jakarta'));
            $response = $this->withToken($token)->withHeader('Idempotency-Key', 'saturday-'.$index)
                ->postJson('/api/v1/attendance/'.$action, $this->capture($token, $action))->assertOk();
            if ($action === 'check-out') {
                $response->assertJsonPath('attendance_session.early_minutes', $early);
            }
        }
        $session = AttendanceSession::sole();
        $this->assertSame('12:05', $session->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame(0, $session->early_minutes);
        $this->assertDatabaseCount('attendance_events', 3);
        $this->getJson('/api/v1/attendance/summary?from=2026-12-05&to=2026-12-05')->assertOk()->assertJsonPath('data.early_clock_out', 0);
        $this->getJson('/api/v1/attendance/history?from=2026-12-05&to=2026-12-05')->assertOk()->assertJsonPath('data.0.early_minutes', 0);
        auth()->forgetGuards();
        $this->withHeader('Authorization', '')->actingAs($admin)->get('/admin/attendance?from=2026-12-05&to=2026-12-05')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.early_minutes', 0));
    }

    public function test_checkout_without_checkin_records_only_exit_and_can_be_repeated(): void
    {
        [$employee, , $admin, $token] = $this->staff();
        $this->location($employee, $admin);
        $this->face();
        config(['hadir.same_checkout_location' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Jakarta'));
        $this->withToken($token)->withHeader('Idempotency-Key', 'exit-without-entry')
            ->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.check_in_at', null)
            ->assertJsonPath('attendance_session.early_minutes', 300);

        $this->travelTo(CarbonImmutable::parse('2026-11-30 17:05', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'second-exit-without-entry')
            ->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))
            ->assertOk()->assertJsonPath('attendance_session.check_in_at', null)
            ->assertJsonPath('attendance_session.early_minutes', 0);

        $session = AttendanceSession::sole();
        $this->assertNull($session->check_in_at);
        $this->assertSame('17:05', $session->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseMissing('attendance_events', ['action' => 'check-in']);
        $this->getJson('/api/v1/attendance/summary?from=2026-11-30&to=2026-11-30')
            ->assertOk()->assertJsonPath('data.no_clock_in', 1)
            ->assertJsonPath('data.no_clock_out', 0)->assertJsonPath('data.early_clock_out', 0);

        auth()->forgetGuards();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Asia/Jakarta'));
        $this->withHeader('Authorization', '')->actingAs($admin)
            ->get('/admin/attendance?from=2026-11-30&to=2026-11-30')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)
                ->where('data.rows.data.0.check_in_at', null));
    }

    public function test_first_checkin_after_checkout_uses_actual_entry_time(): void
    {
        [$employee, , $admin, $token] = $this->staff();
        $this->location($employee, $admin);
        $this->face();
        $this->withToken($token)->withHeader('Idempotency-Key', 'exit-first')
            ->postJson('/api/v1/attendance/check-out', $this->capture($token, 'check-out'))->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:15', 'Asia/Jakarta'));
        $this->withHeader('Idempotency-Key', 'entry-after-exit')
            ->postJson('/api/v1/attendance/check-in', $this->capture($token))
            ->assertOk()->assertJsonPath('status', 'terlambat')
            ->assertJsonPath('attendance_session.late_minutes', 15);

        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertSame('08:15', AttendanceSession::sole()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('07:55', AttendanceSession::sole()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
    }

    public function test_leave_request_uses_work_schedule_and_holidays(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $shift = Shift::first();
        WorkSchedule::create(['employee_id' => $e->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-01']);
        DB::table('holidays')->insert(['date' => '2026-12-01', 'name' => 'Hari libur uji']);
        $payload = ['type' => 'cuti', 'start_date' => '2026-11-30', 'end_date' => '2026-12-01', 'reason' => 'Keperluan keluarga', 'approver_id' => $u->id];

        $this->withToken($token)->withHeader('Idempotency-Key', 'request')->postJson('/api/v1/requests', $payload)->assertOk()->assertJsonPath('data.duration', 1)->assertJsonPath('data.approver_id', $a->id);

        $this->assertDatabaseHas('employee_requests', ['employee_id' => $e->id, 'duration' => 1, 'status' => 'submitted']);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_scoped_admin_cannot_create_location_outside_scope_or_promote_users(): void
    {
        $own = Office::factory()->create();
        $other = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $own->id]);

        $this->actingAs($admin)->post('/admin/locations', ['office_id' => $other->id, 'name' => 'Titik', 'latitude' => -7, 'longitude' => 110, 'radius_m' => 100, 'active' => true])->assertForbidden();
        $this->actingAs($admin)->post('/admin/users', ['role' => 'super_admin'])->assertForbidden();

        $this->assertDatabaseCount('attendance_locations', 0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_self_approval_is_forbidden_even_for_super_admin(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $u->update(['role' => 'super_admin']);
        $request = EmployeeRequest::create(['employee_id' => $e->id, 'office_id' => $e->office_id, 'approver_id' => $u->id, 'type' => 'izin', 'status' => 'submitted', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 1, 'reason' => 'Self approval test']);

        $this->actingAs($u)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertForbidden();

        $this->assertDatabaseCount('approval_actions', 0);
    }

    public function test_mobile_login_issues_expiring_token_and_logout_revokes_it(): void
    {
        $user = User::factory()->create(['password' => 'password-strong-123']);
        Employee::factory()->create(['user_id' => $user->id]);

        $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password-strong-123', 'device_name' => 'iPhone'])->assertOk()->assertJsonStructure(['token', 'expires_at']);
        $this->withToken($login->json('token'))->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_report_job_writes_private_file_and_only_owner_can_download_and_delete_it(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'super_admin']);
        $other = User::factory()->create(['role' => 'super_admin']);
        $id = DB::table('report_exports')->insertGetId(['user_id' => $owner->id, 'format' => 'csv', 'status' => 'pending', 'filters' => json_encode(['from' => '2026-11-30', 'to' => '2026-11-30']), 'office_ids' => '[]', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($owner)->delete(route('reports.destroy', $id))->assertNotFound();

        (new GenerateReport($id))->handle(app(ReportWriter::class));
        $url = URL::temporarySignedRoute('reports.download', now()->addHour(), ['id' => $id]);
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($owner)->get($url)->assertOk()->assertDownload('kehadiran.csv');
        $this->actingAs($owner)->get('/reports/exports/'.$id.'/download')->assertForbidden();

        Storage::disk('local')->assertExists('reports/'.$id.'.csv');
        $this->assertDatabaseHas('report_exports', ['id' => $id, 'status' => 'ready']);

        $this->actingAs($other)->delete(route('reports.destroy', $id))->assertNotFound();
        Storage::disk('local')->assertExists('reports/'.$id.'.csv');
        $this->assertDatabaseHas('report_exports', ['id' => $id]);
        $this->actingAs($owner)->from('/admin/attendance?view=breakdown')->delete(route('reports.destroy', $id))
            ->assertRedirect('/admin/attendance?view=breakdown')->assertSessionHas('success');

        Storage::disk('local')->assertMissing('reports/'.$id.'.csv');
        $this->assertDatabaseMissing('report_exports', ['id' => $id]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $owner->id, 'action' => 'report.delete']);
        $this->get($url)->assertNotFound();
    }

    public function test_correction_approval_changes_session_and_keeps_original_event(): void
    {
        [$e,$u,$a,$token] = $this->staff();
        $this->location($e, $a);
        $this->face();
        $this->withToken($token)->withHeader('Idempotency-Key', 'entry')->postJson('/api/v1/attendance/check-in', $this->capture($token))->assertOk();
        $session = AttendanceSession::first();
        $request = EmployeeRequest::create(['employee_id' => $e->id, 'office_id' => $e->office_id, 'approver_id' => $a->id, 'type' => 'koreksi', 'status' => 'submitted', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'duration' => 1, 'reason' => 'Koreksi jam masuk', 'details' => ['session_id' => $session->id, 'proposed_check_in' => '2026-11-30T08:15:00+07:00', 'proposed_check_out' => null]]);

        $this->actingAs($a)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'late_minutes' => 15, 'status' => 'terlambat']);
        $this->assertDatabaseHas('attendance_events', ['action' => 'check-in', 'server_time' => '2026-11-30 00:55:00']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.correct']);
        Http::assertSentCount(1);
    }

    public function test_mysql_simpeg_source_rejects_unsafe_identifiers_before_connecting(): void
    {
        config(['hadir.simpeg_db.database' => 'simpeg;DROP TABLE users', 'hadir.simpeg_db.username' => 'readonly']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Konfigurasi SIMPEG MySQL tidak lengkap/tidak valid.');

        app(ReadOnlySimpegSource::class)->fetch();
    }
}
