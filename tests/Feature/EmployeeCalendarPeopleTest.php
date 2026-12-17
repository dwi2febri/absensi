<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeCalendarPeopleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_active_employee_calendar_shows_approved_leave_and_birthdays_for_the_month(): void
    {
        Storage::fake('local');
        $viewer = Employee::factory()->create();
        $coworker = Employee::factory()->create(['name' => 'Pegawai A', 'birthday_month_day' => 1217]);
        $inactive = Employee::factory()->create(['active' => false, 'birthday_month_day' => 1217]);
        $leapBirthday = Employee::factory()->create(['birthday_month_day' => 229]);
        $approver = User::factory()->create(['role' => 'super_admin']);
        $leave = [
            'office_id' => $coworker->office_id, 'approver_id' => $approver->id,
            'status' => 'approved', 'type' => 'cuti', 'start_date' => '2026-11-30', 'end_date' => '2026-12-02',
            'reason' => 'Alasan pribadi', 'details' => ['leave_type_name' => 'Cuti pribadi'],
        ];
        EmployeeRequest::create([...$leave, 'employee_id' => $coworker->id]);
        EmployeeRequest::create([...$leave, 'employee_id' => $inactive->id, 'office_id' => $inactive->office_id]);
        EmployeeRequest::create([...$leave, 'employee_id' => $coworker->id, 'status' => 'submitted']);
        EmployeeRequest::create([...$leave, 'employee_id' => $coworker->id, 'type' => 'sakit']);

        $endpoint = '/api/v1/calendar/people';
        $this->getJson($endpoint.'?month=2026-12')->assertUnauthorized();
        $token = User::findOrFail($viewer->user_id)->createToken('calendar-test')->plainTextToken;
        $this->withToken($token)->getJson($endpoint.'?month=2026-12')->assertOk()->assertExactJson(['data' => [
            'leaves' => [['id' => $coworker->id, 'name' => 'Pegawai A', 'start_date' => '2026-11-30', 'end_date' => '2026-12-02', 'photo_path' => null]],
            'birthdays' => [['id' => $coworker->id, 'name' => 'Pegawai A', 'date' => '2026-12-17', 'photo_path' => null]],
            'birthdays_available' => true,
        ]]);
        $this->getJson($endpoint.'?month=2026-13')->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson($endpoint.'?month=2026-02')->assertOk()->assertJsonCount(0, 'data.birthdays');
        $this->getJson($endpoint.'?month=2028-02')->assertOk()
            ->assertJsonPath('data.birthdays.0.id', $leapBirthday->id)
            ->assertJsonPath('data.birthdays.0.date', '2028-02-29');
    }
}
