<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OfficeDeletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_deleting_office_hides_it_disables_points_and_keeps_historical_attendance(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create(['type' => 'KP']);
        $location = AttendanceLocation::factory()->create(['office_id' => $office->id]);
        $employee = Employee::factory()->create();
        $session = AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-11-30', 'status' => 'hadir', 'check_in_at' => '2026-11-30 01:00:00', 'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id, 'office_name' => $office->name, 'name' => $employee->name, 'nip' => $employee->nip]]);
        $this->actingAs($admin)->delete('/admin/offices/'.$office->id)->assertRedirect('/admin/offices')->assertSessionHasNoErrors();
        $this->assertSoftDeleted('offices', ['id' => $office->id]);
        $this->assertFalse($location->fresh()->active);
        $this->assertNull(Office::find($office->id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'office.delete', 'subject' => (string) $office->id]);
        $this->get('/admin/offices')->assertInertia(fn (Assert $page) => $page->has('offices', 1)->where('offices.0.id', $employee->office_id));
        $this->get('/admin/attendance?from=2026-11-30&to=2026-11-30')->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.id', $session->id));
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()->assertJsonPath('data.employee.office_name', $office->name);
    }

    public function test_offices_with_current_employees_or_cash_offices_require_reassignment(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $this->actingAs($admin)->delete('/admin/offices/'.$employee->office_id)->assertSessionHasErrors('office');
        $this->assertNotNull(Office::find($employee->office_id));
        $branch = Branch::create(['code' => '001', 'name' => 'Cabang induk']);
        $parent = Office::factory()->create(['type' => 'KC', 'branch_id' => $branch->id]);
        Office::factory()->create(['type' => 'KK', 'branch_id' => $branch->id]);
        $this->delete('/admin/offices/'.$parent->id)->assertSessionHasErrors('office');
        $this->assertNotNull(Office::find($parent->id));
    }

    public function test_office_deletion_respects_admin_role_and_office_scope(): void
    {
        $office = Office::factory()->create();
        $viewer = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($viewer)->delete('/admin/offices/'.$office->id)->assertForbidden();
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->delete('/admin/offices/'.$office->id)->assertForbidden();
        DB::table('user_offices')->insert(['user_id' => $scoped->id, 'office_id' => $office->id]);
        $this->delete('/admin/offices/'.$office->id)->assertRedirect('/admin/offices');
        $this->assertSoftDeleted($office);
    }
}
