<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

class AttendanceImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_csv_import_creates_missing_sessions_and_preserves_filled_columns(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $employee = Employee::factory()->create(['nip' => '100-001', 'simpeg_id' => 'api:00123']);
        $this->scheduleDays($employee, ['2026-12-14', '2026-12-15']);
        $outside = Employee::factory()->create(['nip' => '100-002']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $session = $this->attendanceSession($employee, ['check_out_at' => '2026-12-15 10:00:00']);
        $outsideSession = $this->attendanceSession($outside);
        $approvedLeave = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-13', 'end_date' => '2026-12-13',
            'duration' => 1, 'reason' => 'Cuti uji',
        ]);
        $before = $session->getRawOriginal();
        $this->travelTo(now()->setDate(2026, 12, 16));

        $csv = "\xEF\xBB\xBF".implode("\n", [
            '"Tanggal absensi";"Jam tercatat";"ID pegawai";"Nama pegawai";"Aksi absensi"',
            '2026-12-15;2026-12-15 07:30:00;00123;Pegawai Uji;CHECK_IN',
            '2026-12-15;17:30;100-001;Pegawai Uji;CHECK_OUT',
            '2026-12-14;07:30;100-001;Pegawai Uji;CHECK_IN',
            '2026-12-13;07:30;100-001;Pegawai Uji;CHECK_IN',
            '2026-12-15;07:30;100-002;Kantor Lain;CHECK_IN',
            '2026-12-15;07:30;tidak-dikenal;;CHECK_IN',
        ]);
        $upload = fn () => UploadedFile::fake()->createWithContent('kehadiran.csv', $csv);
        $preview = $this->actingAs($admin)->postJson(route('attendance.import.store'), ['file' => $upload()])
            ->assertOk()->assertJsonPath('applied', false)->assertJsonPath('filled', 2)->assertJsonPath('created', 1)
            ->assertJsonPath('skipped.filled', 1)->assertJsonPath('skipped.scope', 1)->assertJsonPath('skipped.employee', 1)
            ->assertJsonPath('skipped.leave', 1);
        $this->assertNull($session->fresh()->check_in_at);
        $this->assertDatabaseCount('attendance_sessions', 2);

        $token = $preview->json('preview_token');
        $this->postJson(route('attendance.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('kehadiran.csv', $csv."\n"),
            'preview_token' => $token,
        ])->assertUnprocessable();
        $this->postJson(route('attendance.import.store'), ['file' => $upload(), 'preview_token' => $token])
            ->assertOk()->assertJsonPath('applied', true)->assertJsonPath('filled', 2)->assertJsonPath('created', 1);
        $this->assertSame([...$before, 'check_in_at' => '2026-12-15 00:30:00'], $session->fresh()->getRawOriginal());
        $this->assertNull($outsideSession->fresh()->check_in_at);
        $this->assertDatabaseCount('attendance_sessions', 3);
        $this->assertDatabaseHas('attendance_sessions', [
            'employee_id' => $employee->id, 'work_date' => '2026-12-14', 'check_in_at' => '2026-12-14 00:30:00', 'check_out_at' => null,
        ]);
        $this->assertDatabaseHas('employee_requests', ['id' => $approvedLeave->id, 'status' => 'approved']);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->withoutVite()->get('/admin/attendance?from=2026-12-14&to=2026-12-15&view=recap')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)
            ->where('data.rows.data.0.nip', $employee->nip)
            ->where('data.rows.data.0.attendance_days', 2));
        $this->postJson(route('attendance.import.store'), ['file' => $upload(), 'preview_token' => $token])
            ->assertOk()->assertJsonPath('filled', 0);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_import_can_fill_approved_leave_dates_and_correct_conflicts_without_overwriting_saved_times(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => '100-009']);
        $session = $this->attendanceSession($employee, ['check_in_at' => '2026-12-15 09:05:00']);
        $leave = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14',
            'duration' => 1, 'reason' => 'Cuti uji',
        ]);
        $this->travelTo(now()->setDate(2026, 12, 17));
        $url = route('attendance.import.store');
        $upload = fn () => UploadedFile::fake()->createWithContent('kehadiran.csv', implode("\n", [
            'ID pegawai,Tanggal absensi,Aksi absensi,Jam tercatat',
            '100-009,2026-12-15,Clock In,07:45',
            '100-009,2026-12-15,Clock Out,16:00',
            '100-009,2026-12-14,Clock In,07:45',
            '100-009,2026-12-14,Clock Out,16:00',
        ]));

        $preview = $this->actingAs($admin)->postJson($url, ['file' => $upload()])
            ->assertOk()->assertJsonPath('skipped.leave', 2)->assertJsonPath('skipped.order', 1)
            ->assertJsonPath('order_conflicts.0.nip', '100-009')
            ->assertJsonPath('order_conflicts.0.entry', '2026-12-15 16:05:00')
            ->assertJsonPath('order_conflicts.0.exit', '2026-12-15 16:00:00')
            ->assertJsonPath('order_conflicts.0.entry_row', null)
            ->assertJsonPath('order_conflicts.0.exit_row', 2);
        $options = ['include_approved_leave' => true, 'corrections' => [2 => '2026-12-16 07:00']];
        $this->postJson($url, ['file' => $upload(), ...$options, 'preview_token' => $preview->json('preview_token')])
            ->assertUnprocessable();

        $corrected = $this->postJson($url, ['file' => $upload(), ...$options])
            ->assertOk()->assertJsonPath('filled', 3)->assertJsonPath('approved_leave_rows', 2)
            ->assertJsonPath('order_conflicts', []);
        $this->assertNull($session->fresh()->check_out_at);
        $this->postJson($url, ['file' => $upload(), ...$options, 'preview_token' => $corrected->json('preview_token')])
            ->assertOk()->assertJsonPath('filled', 3);

        $this->assertDatabaseHas('attendance_sessions', [
            'id' => $session->id, 'check_in_at' => '2026-12-15 09:05:00', 'check_out_at' => '2026-12-16 00:00:00',
        ]);
        $this->assertDatabaseHas('attendance_sessions', [
            'employee_id' => $employee->id, 'work_date' => '2026-12-14',
            'check_in_at' => '2026-12-14 00:45:00', 'check_out_at' => '2026-12-14 09:00:00',
        ]);
        $this->assertDatabaseHas('employee_requests', ['id' => $leave->id, 'status' => 'approved']);
    }

    public function test_template_can_be_filled_with_excel_dates_and_preserves_employee_id_text(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => '00123']);
        $session = $this->attendanceSession($employee);
        $this->travelTo(now()->setDate(2026, 12, 16));
        $response = $this->actingAs($admin)->get(route('attendance.import.template'))->assertDownload('template-impor-kehadiran.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'attendance-template-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = (new Xlsx)->load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame([['ID pegawai', 'Tanggal absensi', 'Aksi absensi', 'Jam tercatat']], $sheet->rangeToArray('A1:D1'));
            $sheet->setCellValueExplicit('A2', '00123', DataType::TYPE_STRING);
            $sheet->fromArray([Date::formattedPHPToExcel(2026, 12, 15), 'Clock In', 0.3125], startCell: 'B2');
            $sheet->setCellValueExplicit('A42331', '00123', DataType::TYPE_STRING);
            $sheet->fromArray(['2026-12-15', 'Clock Out', '17:00'], startCell: 'B42331');
            (new XlsxWriter($book))->save($path);
            $book->disconnectWorksheets();
            $upload = fn () => new UploadedFile($path, 'kehadiran.xlsx', test: true);
            $preview = $this->postJson(route('attendance.import.store'), ['file' => $upload()])
                ->assertOk()->assertJsonPath('filled', 2);
            $this->postJson(route('attendance.import.store'), ['file' => $upload(), 'preview_token' => $preview->json('preview_token')])
                ->assertOk()->assertJsonPath('filled', 2);
            $this->assertSame('2026-12-15 00:30:00', $session->fresh()->getRawOriginal('check_in_at'));
            $this->assertSame('2026-12-15 10:00:00', $session->fresh()->getRawOriginal('check_out_at'));
        } finally {
            unlink($path);
        }
    }

    public function test_conflicting_and_invalid_rows_are_skipped_and_monitor_cannot_import(): void
    {
        $employee = Employee::factory()->create(['nip' => '100-001']);
        $this->attendanceSession($employee);
        $this->travelTo(now()->setDate(2026, 12, 16));
        $file = UploadedFile::fake()->createWithContent('kehadiran.csv', implode("\n", [
            'ID pegawai,Tanggal absensi,Aksi absensi,Jam tercatat',
            '100-001,2026-12-15,CHECK_IN,07:30',
            '100-001,2026-12-15,CHECK_IN,07:35',
            '100-001,2026-12-15,CHECK_OUT,99:00',
        ]));
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson(route('attendance.import.store'), ['file' => $file])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson(route('attendance.import.store'), ['file' => $file])
            ->assertOk()->assertJsonPath('filled', 0)->assertJsonPath('skipped.conflict', 2)->assertJsonPath('skipped.invalid', 1);
    }

    public function test_presence_only_import_preserves_existing_sessions_and_approved_leave(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['nip' => '100-001']);
        $this->scheduleDays($employee, ['2026-12-12', '2026-12-14']);
        $existing = $this->attendanceSession($employee, ['check_in_at' => '2026-12-15 00:30:00']);
        $original = $existing->getRawOriginal();
        $leave = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-12-13', 'end_date' => '2026-12-13',
            'duration' => 1, 'reason' => 'Cuti uji',
        ]);
        $this->travelTo(now()->setDate(2026, 12, 16));
        $csv = implode("\n", [
            'ID pegawai,Tanggal absensi,Aksi absensi,Jam tercatat',
            '100-001,2026-12-15,CHECK_OUT,16:00',
            '100-001,2026-12-14,CHECK_IN,09:00',
            '100-001,2026-12-14,CHECK_OUT,07:30',
            '100-001,2026-12-13,CHECK_IN,09:00',
            '100-001,2026-12-13,CHECK_OUT,07:30',
            '100-001,2026-12-12,CHECK_IN,99:00',
            '100-001,2026-12-15,CHECK_IN,99:00',
            '100-001,2026-12-13,CHECK_IN,99:00',
            '100-001,2026-11-31,CHECK_IN,99:00',
        ]);
        $upload = fn () => UploadedFile::fake()->createWithContent('kehadiran.csv', $csv);
        $url = route('attendance.import.store');
        $preview = $this->actingAs($admin)->postJson($url, ['file' => $upload(), 'record_without_times' => true])
            ->assertOk()->assertJsonPath('filled', 0)->assertJsonPath('presence_only', 2)->assertJsonPath('presence_only_rows', 3)
            ->assertJsonPath('current_office', 2)->assertJsonPath('skipped.existing_session', 2)
            ->assertJsonPath('skipped.leave', 3)->assertJsonPath('skipped.invalid', 1);
        $this->assertDatabaseCount('attendance_sessions', 1);

        $input = ['file' => $upload(), 'preview_token' => $preview->json('preview_token')];
        $this->postJson($url, $input)->assertUnprocessable();
        $this->postJson($url, [...$input, 'file' => $upload(), 'record_without_times' => true])
            ->assertOk()->assertJsonPath('applied', true)->assertJsonPath('presence_only', 2);
        $this->assertSame($original, $existing->fresh()->getRawOriginal());
        $this->assertDatabaseHas('employee_requests', ['id' => $leave->id, 'status' => 'approved']);
        $this->assertDatabaseMissing('attendance_sessions', ['employee_id' => $employee->id, 'work_date' => '2026-12-13']);
        $this->assertDatabaseHas('attendance_sessions', [
            'employee_id' => $employee->id, 'work_date' => '2026-12-14', 'status' => 'hadir', 'check_in_at' => null, 'check_out_at' => null,
        ]);
        $this->assertDatabaseHas('attendance_sessions', [
            'employee_id' => $employee->id, 'work_date' => '2026-12-12', 'status' => 'hadir', 'check_in_at' => null, 'check_out_at' => null,
        ]);
        $this->withoutVite()->get('/admin/attendance?from=2026-12-12&to=2026-12-14&view=recap')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.attendance_days', 2));
        $this->postJson($url, [...$input, 'file' => $upload(), 'record_without_times' => true])
            ->assertOk()->assertJsonPath('presence_only', 0)->assertJsonPath('filled', 0);
        $this->assertDatabaseCount('attendance_sessions', 3);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    private function scheduleDays(Employee $employee, array $dates): void
    {
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0]);
        foreach ($dates as $date) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => $date]);
        }
    }

    private function attendanceSession(Employee $employee, array $attributes = []): AttendanceSession
    {
        return AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-15', 'status' => 'hadir',
            'late_minutes' => 5, 'early_minutes' => 10,
            'schedule_snapshot' => ['source' => 'test'],
            'employee_snapshot' => ['office_id' => $employee->office_id],
            ...$attributes,
        ])->fresh();
    }
}
