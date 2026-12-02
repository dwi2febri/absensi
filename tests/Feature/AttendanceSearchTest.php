<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceSearchTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_name_search_applies_to_every_attendance_tab_and_exports_with_office_scope(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        $staff = collect(['Nadia Hadir', 'Nadia Terlambat', 'Nadia Absent', 'Nadia Cuti', 'Budi'])
            ->map(fn (string $name) => Employee::factory()->create(['name' => $name, 'office_id' => $office->id]));
        Employee::factory()->create(['name' => 'Nadia Luar Kantor']);
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
        app(WorkCalendarService::class)->activate($admin, $shift);
        foreach ([$staff[0], $staff[1]] as $index => $employee) {
            AttendanceSession::create([
                'employee_id' => $employee->id, 'work_date' => '2026-11-30', 'status' => $index === 0 ? 'hadir' : 'terlambat',
                'check_in_at' => now(), 'late_minutes' => $index === 0 ? 0 : 15, 'schedule_snapshot' => [],
                'employee_snapshot' => ['office_id' => $office->id, 'office_name' => $office->name, 'name' => $employee->name, 'nip' => $employee->nip],
            ]);
        }
        EmployeeRequest::create(['employee_id' => $staff[3]->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'status' => 'approved', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'reason' => 'Cuti']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Jakarta'));
        $filters = ['from' => '2026-11-30', 'to' => '2026-11-30', 'office_id' => $office->id, 'q' => 'Nadia'];
        foreach (['' => 3, 'hadir' => 1, 'terlambat' => 1, 'alpha' => 1] as $status => $total) {
            $this->actingAs($admin)->get('/admin/attendance?'.http_build_query([...$filters, 'status' => $status]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.q', 'Nadia')->where('data.rows.total', $total)
                ->where('data.rows.data', fn ($rows) => collect($rows)->every(fn ($row) => str_starts_with($row['employee_snapshot']['name'], 'Nadia'))));
        }
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'view' => 'recap']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 4)
            ->where('data.rows.data', fn ($rows) => collect($rows)->every(fn ($row) => str_starts_with($row['name'], 'Nadia'))));
        foreach (['' => 4, 'recap' => 5] as $view => $rowCount) {
            $response = $this->get('/reports/export?'.http_build_query([...$filters, 'view' => $view, 'format' => 'csv']))->assertOk();
            $path = $response->baseResponse->getFile()->getPathname();
            try {
                $content = file_get_contents($path);
                $this->assertStringNotContainsString('Budi', $content);
                $this->assertStringNotContainsString('Nadia Luar Kantor', $content);
                $this->assertCount($rowCount, file($path, FILE_IGNORE_NEW_LINES));
            } finally {
                unlink($path);
            }
        }
        $this->get('/admin/attendance?'.http_build_query([...$filters, 'q' => "Nadia' OR 1=1 --"]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 0));
    }
}
