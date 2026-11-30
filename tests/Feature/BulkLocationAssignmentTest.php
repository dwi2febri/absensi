<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\EmployeeLocationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BulkLocationAssignmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function payload(array $employeeIds, array $overrides = []): array
    {
        return ['employee_ids' => $employeeIds, 'location_mode' => 'map',
            'map_location' => ['name' => 'Acara Simpang Lima', 'latitude' => -6.9903, 'longitude' => 110.4229, 'radius_m' => 150],
            'valid_from' => '2026-12-01', 'valid_until' => '2026-12-01', 'allow_check_in' => true, 'allow_check_out' => true,
            'assignment_reason' => 'Kegiatan bersama sehari', ...$overrides];
    }

    private function point(Office $office): AttendanceLocation
    {
        return AttendanceLocation::create(['office_id' => $office->id, 'name' => 'Titik kantor', 'latitude' => -7.1,
            'longitude' => 110.5, 'radius_m' => 100, 'active' => true]);
    }

    public function test_office_roster_contains_every_active_employee_across_table_pages(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $head = Office::factory()->create(['type' => 'KP']);
        $regional = Office::factory()->create(['type' => 'KW']);
        $branch = Office::factory()->create(['type' => 'KC']);
        Employee::factory()->count(51)->create(['office_id' => $branch->id]);
        Employee::factory()->create(['office_id' => $head->id]);
        Employee::factory()->create(['office_id' => $regional->id]);
        Employee::factory()->create(['office_id' => $branch->id, 'active' => false]);
        $outside = Employee::factory()->create();
        $this->actingAs($admin)->getJson('/admin/location-assignment-options?'.http_build_query(['office_ids' => [$head->id, $regional->id, $branch->id]]))
            ->assertOk()->assertJsonCount(53, 'employees')->assertJsonMissing(['id' => $outside->id]);
    }

    public function test_map_event_is_exclusive_to_checked_employees_and_expires_at_midnight_wib(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setDate(2026, 12, 1)->startOfDay());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        $own = $this->point($office);
        [$first, $second, $unchecked] = Employee::factory()->count(3)->create(['office_id' => $office->id])->all();
        $this->actingAs($admin)->post('/admin/location-assignments/bulk', $this->payload([$first->id, $second->id]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_attendance_locations', 2);
        $event = AttendanceLocation::where('assignment_only', true)->sole();
        $profiles = app(EmployeeLocationService::class);
        $ids = fn (Employee $employee): array => collect($profiles->forEmployee($employee)['locations'])->pluck('location.id')->all();
        $this->assertContains($event->id, $ids($first));
        $this->assertContains($event->id, $ids($second));
        $this->assertNotContains($event->id, $ids($unchecked));
        $this->assertSame(1, $profiles->forEmployee($first)['default_office']['default_count']);
        $this->assertSame(1, $profiles->forEmployee($first)['default_office']['additional_count']);
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(23, 59, 59));
        $this->assertContains($event->id, $ids($first));
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->addSecond());
        $this->assertSame([$own->id], $ids($first));
        $this->assertDatabaseCount('employee_attendance_locations', 2);
        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->matchLocation($first, ['latitude' => $event->latitude, 'longitude' => $event->longitude,
            'accuracy_m' => 5, 'captured_at' => now()->toIso8601String()], 'check-in');
    }

    public function test_existing_point_assignment_starts_and_ends_on_selected_dates(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setDate(2026, 11, 30)->startOfDay());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $point = $this->point(Office::factory()->create(['type' => 'KK']));
        $this->actingAs($admin)->post('/admin/location-assignments/bulk', $this->payload([$employee->id], ['location_mode' => 'existing', 'location_ids' => [$point->id]]))->assertSessionHasNoErrors();
        $service = app(EmployeeLocationService::class);
        $this->assertSame([], $service->forEmployee($employee)['locations']);
        $this->travelTo(now()->addDay());
        $this->assertSame($point->id, $service->forEmployee($employee)['locations'][0]['location']->id);
        $this->travelTo(now()->addDay());
        $this->assertSame([], $service->forEmployee($employee)['locations']);
    }

    public function test_bulk_requires_end_date_and_rejects_invalid_map_points_and_inactive_employees(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $invalid = $this->payload([$employee->id], ['valid_until' => '', 'map_location' => ['name' => 'Acara', 'latitude' => 99, 'longitude' => 0, 'radius_m' => 1]]);
        $this->actingAs($admin)->post('/admin/location-assignments/bulk', $invalid)
            ->assertSessionHasErrors(['valid_until', 'map_location.latitude', 'map_location.radius_m']);
        $employee->update(['active' => false]);
        $this->post('/admin/location-assignments/bulk', $this->payload([$employee->id]))->assertSessionHasErrors('employee_ids');
        $this->assertDatabaseCount('attendance_locations', 0);
        $this->assertDatabaseCount('employee_attendance_locations', 0);
    }

    public function test_office_scope_and_monitor_permissions_are_enforced_for_roster_and_assignment(): void
    {
        $employee = Employee::factory()->create();
        $outside = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $url = '/admin/location-assignment-options?'.http_build_query(['office_ids' => [$outside->office_id]]);
        $this->actingAs($admin)->getJson($url)->assertForbidden();
        $this->post('/admin/location-assignments/bulk', $this->payload([$employee->id, $outside->id]))->assertForbidden();
        $this->assertDatabaseCount('attendance_locations', 0);
        $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($monitor)->getJson($url)->assertForbidden();
        $this->post('/admin/location-assignments/bulk', $this->payload([$employee->id]))->assertForbidden();
    }

    public function test_overlapping_assignments_roll_back_the_entire_batch(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        [$first, $second] = Employee::factory()->count(2)->create()->all();
        $point = $this->point(Office::factory()->create());
        LocationAssignment::create(['employee_id' => $second->id, 'attendance_location_id' => $point->id, 'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-01', 'assigned_by' => $admin->id, 'assignment_reason' => 'Sudah ditugaskan']);
        $this->actingAs($admin)->post('/admin/location-assignments/bulk', $this->payload([$first->id, $second->id], ['location_mode' => 'existing', 'location_ids' => [$point->id]]))->assertSessionHasErrors('location_ids');
        $this->assertDatabaseCount('employee_attendance_locations', 1);
    }
}
