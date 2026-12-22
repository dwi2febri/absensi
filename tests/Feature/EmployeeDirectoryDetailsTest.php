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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeDirectoryDetailsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_absence_list_includes_only_active_employees_with_approved_leave_today(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:15', 'Asia/Jakarta'));
        $viewer = Employee::factory()->create();
        $staffWithLeave = Employee::factory()->create(['name' => 'Cuti']);
        $absent = Employee::factory()->create();
        $sick = Employee::factory()->create(['name' => 'Sakit']);
        $pending = Employee::factory()->create();
        $inactive = Employee::factory()->create(['active' => false]);
        $approver = User::factory()->create(['role' => 'super_admin']);
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0]);
        WorkSchedule::create(['employee_id' => $absent->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-14']);
        AttendanceSession::create([
            'employee_id' => $absent->id, 'work_date' => '2026-12-14', 'status' => 'absent',
            'schedule_snapshot' => [], 'employee_snapshot' => [],
        ]);
        foreach ([[$staffWithLeave, 'cuti', 'approved'], [$inactive, 'cuti', 'approved'], [$sick, 'sakit', 'approved'], [$pending, 'cuti', 'submitted']] as [$employee, $type, $status]) {
            EmployeeRequest::create([
                'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $approver->id,
                'type' => $type, 'status' => $status, 'start_date' => '2026-12-14', 'end_date' => '2026-12-15',
                'reason' => 'Alasan pribadi',
                'details' => ['leave_type_name' => $type === 'cuti' ? 'Cuti Tahunan' : 'Sakit Dengan Surat Dokter'],
            ]);
        }

        $url = '/api/v1/directory/absent-today';
        Storage::fake('local');
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->token($viewer))->getJson($url)->assertOk()->assertExactJson([
            'data' => [
                ['id' => $staffWithLeave->id, 'name' => 'Cuti', 'photo_path' => null, 'absence' => ['type' => 'cuti', 'label' => 'Cuti Tahunan', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15']],
                ['id' => $sick->id, 'name' => 'Sakit', 'photo_path' => null, 'absence' => ['type' => 'sakit', 'label' => 'Sakit Dengan Surat Dokter', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15']],
            ],
        ]);
    }

    public function test_employee_detail_returns_directory_fields_and_rejects_inactive_employees(): void
    {
        $viewer = Employee::factory()->create();
        $office = Office::factory()->create(['name' => 'Kantor Contoh']);
        $coworker = Employee::factory()->create([
            'office_id' => $office->id, 'name' => 'Pegawai Contoh', 'position' => 'Analis',
            'email' => 'pegawai@example.test', 'phone' => '081234567890', 'birthday_month_day' => 1214,
        ]);
        $inactive = Employee::factory()->create(['active' => false]);

        $url = '/api/v1/directory/employees/';
        $this->getJson($url.$coworker->id)->assertUnauthorized();
        $this->withToken($this->token($viewer))->getJson($url.$coworker->id)
            ->assertOk()->assertJsonPath('data.name', 'Pegawai Contoh')->assertJsonPath('data.office_name', 'Kantor Contoh')
            ->assertJsonPath('data.email', 'pegawai@example.test')->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.birthday_month_day')->assertJsonMissingPath('data.simpeg_id');
        $this->getJson($url.$inactive->id)->assertNotFound();
    }

    public function test_directory_photo_returns_versioned_small_thumbnail_for_authentication_only(): void
    {
        $viewer = Employee::factory()->create();
        $coworker = Employee::factory()->create();
        Storage::fake('local')->put('employee-photos/'.$coworker->id.'.jpg', UploadedFile::fake()->image('foto.jpg', 480, 240)->getContent());
        $url = '/api/v1/directory/employees/'.$coworker->id;
        $this->getJson($url.'/photo?size=avatar')->assertUnauthorized();
        $path = $this->withToken($this->token($viewer))->getJson($url)->assertOk()->json('data.photo_path');
        $response = $this->get('/api/v1/'.$path)->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
        parse_str(parse_url($path, PHP_URL_QUERY), $params);
        $response->assertHeader('X-Semar-Avatar-Version', $params['v']);
        $size = getimagesizefromstring($response->streamedContent());
        $this->assertSame([192, 96], array_slice($size, 0, 2));
    }

    public function test_directory_photo_limit_does_not_block_directory_data(): void
    {
        $this->freezeTime();
        $viewer = Employee::factory()->create();
        $coworker = Employee::factory()->create();
        Storage::fake('local')->put('employee-photos/'.$coworker->id.'.jpg', 'Foto uji');
        $photo = '/api/v1/directory/employees/'.$coworker->id.'/photo';

        $this->getJson($photo)->assertUnauthorized();
        $this->withToken($this->token($viewer));
        for ($attempt = 0; $attempt < 120; $attempt++) {
            $this->get($photo)->assertOk();
        }
        $this->getJson($photo)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->getJson('/api/v1/directory/employees')->assertOk();
        $this->getJson('/api/v1/directory/absent-today')->assertOk();
        $this->getJson('/api/v1/directory/employees/'.$coworker->id)->assertOk();
    }

    private function token(Employee $employee): string
    {
        return User::findOrFail($employee->user_id)->createToken('directory-test')->plainTextToken;
    }
}
