<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\LocationAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmployeeLocationEditTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_edit_preserves_existing_selection_and_updates_without_duplicate_assignments(): void
    {
        $this->withoutVite();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 30)->startOfDay());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $old = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $added = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $assignment = LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $old->id, 'valid_from' => '2026-11-01', 'valid_until' => null, 'allow_check_in' => false, 'allow_check_out' => true, 'assigned_by' => $admin->id, 'assignment_reason' => 'Penugasan awal']);
        $this->actingAs($admin)->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.assignments.0.attendance_location_id', $old->id)->where('data.assignments.0.allow_check_in', false)
            ->where('data.assignments.0.assignment_reason', 'Penugasan awal')
            ->where('data.locationAccess.'.$employee->id.'.default_locations', [['id' => $old->id, 'name' => $old->name], ['id' => $added->id, 'name' => $added->name]]));
        $url = '/admin/employees/'.$employee->id.'/location-assignments';
        $data = ['assignment_ids' => [$assignment->id], 'location_ids' => [$old->id, $added->id], 'valid_from' => '2026-11-01', 'valid_until' => '2026-12-31', 'allow_check_in' => true, 'allow_check_out' => false, 'assignment_reason' => 'Pengaturan baru'];
        $this->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_attendance_locations', 2);
        $this->assertDatabaseHas('employee_attendance_locations', ['id' => $assignment->id, 'allow_check_in' => true, 'allow_check_out' => false, 'assignment_reason' => 'Pengaturan baru']);
        $second = LocationAssignment::where('attendance_location_id', $added->id)->firstOrFail();
        $data['assignment_ids'][] = $second->id;
        $this->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_attendance_locations', 2);
        $data['location_ids'] = [$added->id];
        $this->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-11-29', $assignment->fresh()->valid_until);
        $this->assertSame('2026-12-31', $second->fresh()->valid_until);
        $this->assertDatabaseHas('audit_logs', ['action' => 'location.update', 'subject' => (string) $employee->id]);
    }

    public function test_edit_rejects_other_employees_assignments_and_overlapping_periods_atomically(): void
    {
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 30)->startOfDay());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $base = ['employee_id' => $employee->id, 'attendance_location_id' => $location->id, 'valid_from' => '2026-11-01', 'valid_until' => '2026-11-30', 'allow_check_in' => true, 'allow_check_out' => true, 'assigned_by' => $admin->id, 'assignment_reason' => 'Awal'];
        $assignment = LocationAssignment::create($base);
        $future = LocationAssignment::create([...$base, 'valid_from' => '2026-12-01', 'valid_until' => null]);
        $data = ['assignment_ids' => [$assignment->id], 'location_ids' => [$location->id], 'valid_from' => '2026-11-01', 'valid_until' => null, 'allow_check_in' => true, 'allow_check_out' => true, 'assignment_reason' => 'Bentrok'];
        $url = '/admin/employees/'.$employee->id.'/location-assignments';
        $this->actingAs($admin)->put($url, $data)->assertSessionHasErrors('location_ids');
        $this->assertSame('Awal', $assignment->fresh()->assignment_reason);
        $other = Employee::factory()->create();
        $this->put('/admin/employees/'.$other->id.'/location-assignments', $data)->assertNotFound();
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $scoped->id, 'office_id' => $employee->office_id]);
        $outside = AttendanceLocation::factory()->create();
        $this->actingAs($scoped)->put($url, [...$data, 'location_ids' => [$outside->id]])->assertForbidden();
        $this->assertDatabaseCount('employee_attendance_locations', 2);
        $viewer = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($viewer)->put($url, $data)->assertForbidden();
    }
}
