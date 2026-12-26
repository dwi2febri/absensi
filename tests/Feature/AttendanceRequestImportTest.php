<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceImport;
use App\Services\AttendanceRequestImport;
use App\Services\ReportService;
use App\Services\WorkCalendarService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AttendanceRequestImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_wide_request_workbooks_preserve_every_row_and_text_value_across_read_batches(): void
    {
        $rows = [];
        for ($number = 1; $number <= 3000; $number++) {
            $rows[] = [
                'REQ-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT), '00123', 'ATTENDANCE_ERROR', 'APPROVED',
                '2026-12-15', '2026-12-15', '2026-12-15', 'BOTH', '07:45:00', '16:00:00',
                "Koreksi baris {$number}\nJam masuk dan pulang", 'Catatan admin '.$number,
                '2026-12-16 07:00:00', '2026-12-16 08:00:00',
            ];
        }
        $file = ($this->workbook($rows))();

        $actual = iterator_to_array(app(AttendanceImport::class)->excelRows($file->getPathname(), 32), false);

        $this->assertSame([AttendanceRequestImport::HEADERS, ...$rows], $actual);
    }

    public function test_preview_and_confirmation_import_requests_and_apply_only_approved_attendance_changes(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0]);
        foreach (['2026-12-14', '2026-12-15'] as $date) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => $date]);
        }
        $session = $this->attendanceSession($employee, '2026-12-15');
        $leaveDay = $this->attendanceSession($employee, '2026-12-14');
        $rejectedDay = $this->attendanceSession($employee, '2026-12-13');
        $rows = [
            ['RH-1', 'EMP-001', 'ATTENDANCE_ERROR', 'APPROVED', '2026-12-15', null, null, 'CHECK_OUT', '10:00', '17:00', 'Koreksi pulang'],
            ['RH-2', 'EMP-001', 'SAKIT', 'APPROVED', '2026-12-14'],
            ['RH-3', 'EMP-001', 'ATTENDANCE_ERROR', 'REJECTED', '2026-12-13'],
            ['RH-4', 'EMP-001', 'DINAS_LUAR', 'PENDING', '2026-12-16'],
            ['RH-5', 'EMP-001', 'ATTENDANCE_ERROR', 'APPROVED', '2026-12-15', null, null, 'CHECK_OUT', null, '06:00'],
            ['RH-6', 'UNKNOWN', 'CUTI', 'APPROVED', '2026-12-14'],
        ];
        $upload = $this->workbook($rows);

        $preview = $this->actingAs($admin)->postJson(route('attendance.requests-import.store'), ['file' => $upload()])
            ->assertOk()->assertJsonPath('total', 6)->assertJsonPath('ready', 5)
            ->assertJsonPath('attendance_changed', 2)->assertJsonPath('applied', false)
            ->assertJsonPath('issues.0.row', 6)->assertJsonPath('issues.0.skipped', false)
            ->assertJsonPath('issues.1.row', 7)->assertJsonPath('issues.1.skipped', true);
        $this->assertDatabaseCount('employee_requests', 0);
        $this->assertSame('hadir', $leaveDay->fresh()->status);

        $this->postJson(route('attendance.requests-import.store'), ['file' => $upload(), 'preview_token' => $preview->json('preview_token')])
            ->assertOk()->assertJsonPath('applied', true)->assertJsonPath('ready', 5);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-15 00:45:00', 'check_out_at' => '2026-12-15 10:00:00']);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $leaveDay->id, 'status' => 'sakit', 'check_in_at' => '2026-12-14 00:45:00']);
        $this->assertSame('hadir', $rejectedDay->fresh()->status);
        $this->assertDatabaseHas('employee_requests', ['employee_id' => $employee->id, 'type' => 'izin', 'status' => 'submitted']);
        $this->assertDatabaseHas('employee_requests', [
            'employee_id' => $employee->id, 'status' => 'approved', 'details->ruang_hadir_id' => 'RH-5',
            'details->import_attendance_issue' => 'Jam koreksi bentrok dengan catatan SEMAR atau belum terjadi.',
        ]);
        $this->assertDatabaseCount('approval_actions', 4);
        $this->assertDatabaseCount('notifications', 0);

        $recap = app(ReportService::class)->attendanceRecap($admin, ['from' => '2026-12-14', 'to' => '2026-12-15', 'employee_id' => $employee->id])->first();
        $this->assertSame(1, $recap['attendance_days']);
        $this->assertSame(1, $recap['sakit']);

        $this->postJson(route('attendance.requests-import.store'), ['file' => $upload()])
            ->assertOk()->assertJsonPath('ready', 0)->assertJsonPath('preview_token', null);
        $this->assertDatabaseCount('employee_requests', 5);
    }

    public function test_confirmation_rejects_stale_attendance_and_preview_respects_office_scope(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $outside = Employee::factory()->create(['nip' => 'EMP-002']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $session = $this->attendanceSession($employee, '2026-12-15');
        $upload = $this->workbook([
            ['RH-1', 'EMP-001', 'ATTENDANCE_ERROR', 'APPROVED', '2026-12-15', null, null, 'CHECK_OUT', null, '17:00'],
            ['RH-2', 'EMP-002', 'OVERNIGHT', 'APPROVED', '2026-12-15'],
        ]);
        $preview = $this->actingAs($admin)->postJson(route('attendance.requests-import.store'), ['file' => $upload()])
            ->assertOk()->assertJsonPath('ready', 1)->assertJsonPath('issues.0.row', 3);

        $session->update(['check_out_at' => '2026-12-15 09:30:00']);
        $this->postJson(route('attendance.requests-import.store'), ['file' => $upload(), 'preview_token' => $preview->json('preview_token')])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_out_at' => '2026-12-15 09:30:00']);
        $this->assertDatabaseMissing('employee_requests', ['employee_id' => $outside->id]);
        $this->assertDatabaseCount('employee_requests', 0);
    }

    public function test_template_and_approved_cuti_use_the_work_calendar_and_register_leave_usage(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        $upload = $this->workbook([['RH-1', 'EMP-001', 'CUTI', 'APPROVED', null, '2026-12-14', '2026-12-14']]);

        $template = $this->actingAs($admin)->get(route('attendance.requests-import.template'))->assertDownload('template-impor-pengajuan.xlsx');
        $this->assertStringStartsWith('PK', $template->streamedContent());
        $preview = $this->postJson(route('attendance.requests-import.store'), ['file' => $upload()])
            ->assertOk()->assertJsonPath('ready', 1)->assertJsonPath('attendance_overwritten', 0);
        $this->postJson(route('attendance.requests-import.store'), ['file' => $upload(), 'preview_token' => $preview->json('preview_token')])
            ->assertOk()->assertJsonPath('by_type.cuti', 1);

        $this->assertDatabaseHas('employee_requests', ['employee_id' => $employee->id, 'type' => 'cuti', 'duration' => 1, 'status' => 'approved']);
        $this->assertDatabaseHas('attendance_sessions', ['employee_id' => $employee->id, 'work_date' => '2026-12-14', 'status' => 'cuti', 'check_in_at' => null]);
        $this->assertDatabaseHas('leave_ledger', ['change' => -1]);
        $recap = app(ReportService::class)->attendanceRecap($admin, ['from' => '2026-12-14', 'to' => '2026-12-14', 'employee_id' => $employee->id])->first();
        $this->assertSame(1, $recap['cuti']);
        $this->assertSame(0, $recap['attendance_days']);
    }

    public function test_distinct_overlapping_requests_and_cross_year_leave_are_imported_without_double_charging(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        $upload = $this->workbook([
            ['RH-1', 'EMP-001', 'CUTI', 'APPROVED', null, '2026-12-14', '2026-12-14'],
            ['RH-2', 'EMP-001', 'CUTI', 'APPROVED', null, '2026-12-14', '2026-12-14'],
            ['RH-3', 'EMP-001', 'CUTI', 'PENDING', null, '2026-12-31', '2027-01-05'],
        ]);
        $url = route('attendance.requests-import.store');
        $preview = $this->actingAs($admin)->postJson($url, ['file' => $upload()])
            ->assertOk()->assertJsonPath('total', 3)->assertJsonPath('ready', 4);
        $this->postJson($url, ['file' => $upload(), 'preview_token' => $preview->json('preview_token')])
            ->assertOk()->assertJsonPath('ready', 4);

        $this->assertDatabaseCount('leave_ledger', 1);
        $this->assertDatabaseHas('employee_requests', ['details->ruang_hadir_id' => 'RH-2', 'duration' => 0]);
        $this->assertDatabaseHas('employee_requests', ['details->ruang_hadir_id' => 'RH-3', 'start_date' => '2026-12-31', 'end_date' => '2026-12-31']);
        $this->assertDatabaseHas('employee_requests', ['details->ruang_hadir_id' => 'RH-3:2027', 'start_date' => '2027-01-01', 'end_date' => '2027-01-05']);
        $this->postJson($url, ['file' => $upload()])->assertOk()->assertJsonPath('ready', 0);
    }

    public function test_optional_reimport_updates_the_same_request_without_resetting_decisions_or_debiting_leave_again(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $leaveType = DB::table('leave_types')->insertGetId(['name' => 'Cuti Melahirkan', 'default_days' => 90, 'active' => true]);
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14',
            'duration' => 1, 'reason' => 'Alasan lama',
            'details' => ['ruang_hadir_id' => 'RH-1', 'leave_type_id' => $leaveType, 'leave_type_name' => 'Cuti Melahirkan'],
        ]);
        $upload = $this->workbook([['RH-1', 'EMP-001', 'CUTI', 'PENDING', '2026-12-14', null, null, null, null, null, 'Alasan dari Excel']]);
        $url = route('attendance.requests-import.store');
        $this->actingAs($admin)->postJson($url, ['file' => $upload()])->assertOk()->assertJsonPath('ready', 0);
        $preview = $this->postJson($url, ['file' => $upload(), 'reimport_existing' => true])
            ->assertOk()->assertJsonPath('reimported', 1)->assertJsonPath('ready', 1);
        $token = $preview->json('preview_token');

        $this->postJson($url, ['file' => $upload(), 'preview_token' => $token])->assertUnprocessable();
        $this->postJson($url, ['file' => $upload(), 'preview_token' => $token, 'reimport_existing' => true])
            ->assertOk()->assertJsonPath('reimported', 1)->assertJsonPath('applied', true);

        $this->assertDatabaseCount('employee_requests', 1);
        $this->assertDatabaseHas('employee_requests', [
            'id' => $request->id, 'status' => 'approved', 'reason' => 'Alasan dari Excel', 'duration' => 1,
            'details->leave_type_id' => $leaveType, 'details->leave_type_name' => 'Cuti Melahirkan',
        ]);
        $this->assertDatabaseCount('leave_ledger', 0);
        $this->assertDatabaseCount('approval_actions', 0);
    }

    public function test_optional_reimport_reapplies_a_changed_approved_clock_without_creating_another_request(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => 'EMP-001']);
        $session = $this->attendanceSession($employee, '2026-12-15');
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'koreksi', 'status' => 'approved', 'start_date' => '2026-12-15', 'end_date' => '2026-12-15',
            'duration' => 1, 'reason' => 'Koreksi pulang',
            'details' => ['ruang_hadir_id' => 'RH-1', 'proposed_check_out' => '2026-12-15T16:00:00+07:00'],
        ]);
        $upload = $this->workbook([['RH-1', 'EMP-001', 'ATTENDANCE_ERROR', 'APPROVED', '2026-12-15', null, null, 'CHECK_OUT', null, '17:30']]);
        $url = route('attendance.requests-import.store');
        $preview = $this->actingAs($admin)->postJson($url, ['file' => $upload(), 'reimport_existing' => true])
            ->assertOk()->assertJsonPath('reimported', 1)->assertJsonPath('attendance_overwritten', 1);
        $this->postJson($url, ['file' => $upload(), 'preview_token' => $preview->json('preview_token'), 'reimport_existing' => true])
            ->assertOk()->assertJsonPath('attendance_overwritten', 1);

        $this->assertDatabaseCount('employee_requests', 1);
        $this->assertSame('2026-12-15T17:30:00+07:00', $request->fresh()->details['proposed_check_out']);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-15 00:45:00', 'check_out_at' => '2026-12-15 10:30:00']);
    }

    private function attendanceSession(Employee $employee, string $date): AttendanceSession
    {
        return AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => $date, 'status' => 'hadir',
            'check_in_at' => $date.' 00:45:00', 'check_out_at' => $date.' 09:00:00',
            'late_minutes' => 0, 'early_minutes' => 0, 'schedule_snapshot' => [],
            'employee_snapshot' => ['name' => $employee->name, 'nip' => $employee->nip, 'office_id' => $employee->office_id],
        ]);
    }

    private function workbook(array $rows): \Closure
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([AttendanceRequestImport::HEADERS, ...$rows], null);
        $stream = fopen('php://temp', 'w+b');
        (new Xlsx($book))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        $book->disconnectWorksheets();

        return fn () => UploadedFile::fake()->createWithContent('pengajuan.xlsx', $content);
    }
}
