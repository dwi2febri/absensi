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
use Tests\TestCase;

class EmployeeDirectoryDetailsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_absence_list_uses_wib_and_distinguishes_approved_leave_from_open_shifts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 16:30', 'Asia/Jakarta'));
        $viewer = Employee::factory()->create();
        $onLeave = Employee::factory()->create(['name' => 'Cuti']);
        $absent = Employee::factory()->create(['name' => 'Absen']);
        $working = Employee::factory()->create();
        $present = Employee::factory()->create();
        $inactive = Employee::factory()->create(['active' => false]);
        $approver = User::factory()->create(['role' => 'super_admin']);
        $shortShift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0]);
        $longShift = Shift::create(['name' => 'Sore', 'start_time' => '08:00', 'end_time' => '17:00', 'grace_minutes' => 0]);
        foreach ([[$absent, $shortShift], [$present, $shortShift], [$working, $longShift]] as [$employee, $shift]) {
            WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-14']);
        }
        AttendanceSession::create([
            'employee_id' => $present->id, 'work_date' => '2026-12-14', 'status' => 'hadir',
            'schedule_snapshot' => [], 'employee_snapshot' => [],
        ]);
        foreach ([[$onLeave, 'approved'], [$inactive, 'approved'], [$working, 'submitted']] as [$employee, $status]) {
            EmployeeRequest::create([
                'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $approver->id,
                'type' => 'cuti', 'status' => $status, 'start_date' => '2026-12-14', 'end_date' => '2026-12-15',
                'reason' => 'Alasan pribadi',
            ]);
        }

        $url = '/api/v1/directory/absent-today';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->token($viewer))->getJson($url)->assertOk()->assertExactJson([
            'data' => [['id' => $absent->id, 'name' => 'Absen'], ['id' => $onLeave->id, 'name' => 'Cuti']],
        ]);
    }

    public function test_employee_detail_returns_directory_fields_and_rejects_inactive_employees(): void
    {
        $viewer = Employee::factory()->create();
        $office = Office::factory()->create(['name' => 'Kantor Contoh']);
        $coworker = Employee::factory()->create([
            'office_id' => $office->id, 'name' => 'Pegawai Contoh', 'position' => 'Analis',
            'email' => 'pegawai@example.test', 'phone' => null, 'birthday_month_day' => 1214,
        ]);
        $inactive = Employee::factory()->create(['active' => false]);

        $url = '/api/v1/directory/employees/';
        $this->getJson($url.$coworker->id)->assertUnauthorized();
        $this->withToken($this->token($viewer))->getJson($url.$coworker->id)
            ->assertOk()->assertJsonPath('data.name', 'Pegawai Contoh')->assertJsonPath('data.office_name', 'Kantor Contoh')
            ->assertJsonPath('data.email', 'pegawai@example.test')->assertJsonPath('data.phone', null)
            ->assertJsonMissingPath('data.birthday_month_day')->assertJsonMissingPath('data.simpeg_id');
        $this->getJson($url.$inactive->id)->assertNotFound();
    }

    private function token(Employee $employee): string
    {
        return User::findOrFail($employee->user_id)->createToken('directory-test')->plainTextToken;
    }
}
