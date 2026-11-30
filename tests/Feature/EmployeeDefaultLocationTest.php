<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\EmployeeLocationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeDefaultLocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function point(Office $office, array $data = []): AttendanceLocation
    {
        return AttendanceLocation::create(['office_id' => $office->id, 'name' => 'Titik '.$office->name, 'latitude' => -7, 'longitude' => 110.4, 'radius_m' => 100, 'active' => true, ...$data]);
    }

    private function assignment(Employee $employee, AttendanceLocation $location, array $data = []): LocationAssignment
    {
        return LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $location->id, 'valid_from' => today('Asia/Jakarta')->toDateString(), 'allow_check_in' => true, 'allow_check_out' => true, 'assigned_by' => User::factory()->create(['role' => 'super_admin'])->id, 'assignment_reason' => 'Lokasi tambahan', ...$data]);
    }

    public function test_current_office_is_allowed_by_default_without_manual_assignment(): void
    {
        $employee = Employee::factory()->create();
        $office = Office::findOrFail($employee->office_id);
        $point = $this->point($office);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $this->assertSame('ready', $profile['default_office']['status']);
        $this->assertSame(1, $profile['default_office']['default_count']);
        $this->assertSame($office->code, $profile['default_office']['office_code']);
        $this->assertSame('office_default', $profile['locations'][0]['source']);
        $this->assertNull($profile['locations'][0]['assignment']);
        $matched = app(AttendanceService::class)->matchLocation($employee, ['latitude' => -7, 'longitude' => 110.4, 'accuracy_m' => 5, 'captured_at' => now()->toIso8601String()], 'check-in');
        $this->assertSame($point->id, $matched['location']->id);
        $this->assertDatabaseCount('employee_attendance_locations', 0);
    }

    public function test_office_transfer_automatically_replaces_default_location(): void
    {
        $employee = Employee::factory()->create();
        $old = $this->point(Office::findOrFail($employee->office_id));
        $newOffice = Office::factory()->create();
        $new = $this->point($newOffice);
        $employee->update(['office_id' => $newOffice->id]);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee->fresh());
        $this->assertSame($new->id, $profile['locations'][0]['location']->id);
        $this->assertNotContains($old->id, array_map(fn ($entry) => $entry['location']->id, $profile['locations']));
    }

    public function test_cash_office_does_not_inherit_its_parent_branch_point(): void
    {
        $branch = Branch::create(['code' => '001', 'name' => 'Cabang']);
        $parent = Office::factory()->create(['branch_id' => $branch->id]);
        $this->point($parent);
        $cash = Office::factory()->create(['type' => 'KK', 'branch_id' => $branch->id]);
        $employee = Employee::factory()->create(['office_id' => $cash->id]);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $this->assertSame('missing', $profile['default_office']['status']);
        $this->assertSame([], $profile['locations']);
    }

    public function test_unreviewed_coordinates_are_marked_and_blocked_even_when_active_and_manually_assigned(): void
    {
        $employee = Employee::factory()->create();
        $point = $this->point(Office::findOrFail($employee->office_id), ['requires_review' => true]);
        $this->assignment($employee, $point);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $this->assertSame('review', $profile['default_office']['status']);
        $this->assertSame([], $profile['locations']);
        $this->expectException(ValidationException::class);
        app(AttendanceService::class)->matchLocation($employee, ['latitude' => -7, 'longitude' => 110.4, 'accuracy_m' => 5, 'captured_at' => now()->toIso8601String()], 'check-in');
    }

    public function test_approved_coordinate_becomes_available_without_reassigning_employees(): void
    {
        $employee = Employee::factory()->create();
        $point = $this->point(Office::findOrFail($employee->office_id), ['requires_review' => true, 'active' => false]);
        $this->assertSame('review', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
        $point->update(['requires_review' => false, 'active' => true]);
        $this->assertSame('ready', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
        $this->assertDatabaseCount('employee_attendance_locations', 0);
    }

    public function test_manual_additions_are_deduplicated_and_direction_permissions_override_defaults(): void
    {
        $employee = Employee::factory()->create();
        $own = $this->point(Office::findOrFail($employee->office_id));
        $extra = $this->point(Office::factory()->create());
        $this->assignment($employee, $own, ['allow_check_in' => false]);
        $this->assignment($employee, $extra);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $this->assertCount(2, $profile['locations']);
        $this->assertSame(1, $profile['default_office']['additional_count']);
        $default = collect($profile['locations'])->firstWhere('source', 'office_default');
        $this->assertFalse($default['permissions']['allow_check_in']);
        $this->assertTrue($default['permissions']['allow_check_out']);
    }

    public function test_future_and_expired_extra_assignments_are_not_allowed_but_own_office_remains_default(): void
    {
        $employee = Employee::factory()->create();
        $own = $this->point(Office::findOrFail($employee->office_id));
        $this->assignment($employee, $own, ['valid_from' => today('Asia/Jakarta')->subDays(2)->toDateString(), 'valid_until' => today('Asia/Jakarta')->subDay()->toDateString(), 'allow_check_in' => false]);
        $extra = $this->point(Office::factory()->create());
        $this->assignment($employee, $extra, ['valid_from' => today('Asia/Jakarta')->addDay()->toDateString()]);
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $this->assertCount(1, $profile['locations']);
        $this->assertSame($own->id, $profile['locations'][0]['location']->id);
        $this->assertTrue($profile['locations'][0]['permissions']['allow_check_in']);
    }

    public function test_missing_inactive_and_unassigned_offices_have_distinct_markers(): void
    {
        $employee = Employee::factory()->create();
        $this->assertSame('missing', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
        $point = $this->point(Office::findOrFail($employee->office_id), ['active' => false]);
        $this->assertSame('inactive', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
        $point->update(['active' => true]);
        Office::whereKey($employee->office_id)->update(['active' => false]);
        $this->assertSame([], app(EmployeeLocationService::class)->forEmployee($employee)['locations']);
        $employee->update(['office_id' => null]);
        $this->assertSame('unassigned', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
    }

    public function test_employee_directory_and_mobile_receive_the_same_default_and_pending_status(): void
    {
        $employee = Employee::factory()->create();
        $this->point(Office::findOrFail($employee->office_id));
        $pending = Employee::factory()->create();
        $this->point(Office::findOrFail($pending->office_id), ['requires_review' => true]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->get('/admin/employees')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.locationAccess.'.$employee->id.'.default_count', 1)->where('data.locationAccess.'.$pending->id.'.status', 'review'));
        Sanctum::actingAs(User::findOrFail($employee->user_id), ['mobile']);
        $this->getJson('/api/v1/me/attendance-locations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'office_default')->assertJsonPath('data.0.assignment', null)->assertJsonPath('data.0.permissions.allow_check_in', true)->assertJsonPath('default_office.status', 'ready');
    }

    public function test_directory_filters_by_effective_location_before_pagination(): void
    {
        $missing = Employee::factory()->create(['name' => 'C Tanpa titik']);
        $pending = Employee::factory()->create(['name' => 'B Perlu ditinjau']);
        $withAddition = Employee::factory()->create(['name' => 'A Titik tambahan']);
        $extra = $this->point(Office::factory()->create());
        $this->point(Office::findOrFail($pending->office_id), ['requires_review' => true]);
        $this->assignment($withAddition, $extra);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->get('/admin/employees?location_status=missing&per_page=15')
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2)
                ->where('data.rows.data.0.id', $pending->id)
                ->where('data.rows.data.1.id', $missing->id));
        $this->get('/admin/employees?location_status=available')
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.id', $withAddition->id));
    }

    public function test_directory_warning_clears_when_an_additional_location_is_usable_and_returns_when_it_is_disabled(): void
    {
        $this->withoutVite();
        $employee = Employee::factory()->create();
        $extra = $this->point(Office::factory()->create());
        $this->assignment($employee, $extra);
        $this->assertSame('missing', app(EmployeeLocationService::class)->forEmployee($employee)['default_office']['status']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.locationAccess.'.$employee->id.'.status', 'ready')
            ->where('data.locationAccess.'.$employee->id.'.allowed_count', 1)
            ->where('data.locationAccess.'.$employee->id.'.default_count', 0));
        $extra->update(['active' => false]);
        $this->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.locationAccess.'.$employee->id.'.status', 'missing')
            ->where('data.locationAccess.'.$employee->id.'.allowed_count', 0));
    }
}
