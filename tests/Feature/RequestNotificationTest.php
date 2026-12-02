<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RequestNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_pending_notifications_follow_office_scope_and_open_the_exact_request(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['name' => 'Pegawai Satu']);
        $other = Employee::factory()->create(['name' => 'Pegawai Luar Kantor']);
        $data = ['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id, 'type' => 'cuti', 'status' => 'submitted', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'reason' => 'Keperluan keluarga', 'details' => ['leave_type_name' => 'Cuti tahunan']];
        $first = EmployeeRequest::create($data);
        EmployeeRequest::create([...$data, 'status' => 'approved']);
        $outside = EmployeeRequest::create([...$data, 'employee_id' => $other->id, 'office_id' => $other->office_id]);
        $this->actingAs($admin)->get('/admin/attendance')->assertInertia(fn (Assert $page) => $page
            ->where('requestNotifications.total', 2)->has('requestNotifications.items', 2));
        $this->get('/admin/requests?selected_request='.$first->id)->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.id', $first->id));
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $scoped->id, 'office_id' => $employee->office_id]);
        $this->actingAs($scoped)->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->where('requestNotifications.total', 1)->has('requestNotifications.items', 1)
            ->where('requestNotifications.items.0.employee_name', 'Pegawai Satu')
            ->where('requestNotifications.items.0.leave_type_name', 'Cuti tahunan'));
        $this->get('/admin/requests?selected_request='.$outside->id)->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 0));
        $first->update(['status' => 'approved']);
        $this->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('requestNotifications.total', 0)->has('requestNotifications.items', 0));
    }
}
