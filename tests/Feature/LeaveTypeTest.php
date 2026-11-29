<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveTypeTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_global_admin_can_manage_leave_types_and_legacy_reports_keep_working(): void
    {
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->get('/admin/leave-types')->assertForbidden();
        $this->post('/admin/leave-types', ['name' => 'Cuti khusus', 'active' => true])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->get('/admin/reports')->assertInertia(fn (Assert $page) => $page->where('page', 'attendance'));
        $this->from('/admin/leave-types')->post('/admin/leave-types', ['name' => 'Cuti khusus', 'active' => true])
            ->assertRedirect('/admin/leave-types')->assertSessionHasNoErrors();
        $id = DB::table('leave_types')->where('name', 'Cuti khusus')->value('id');
        $this->put('/admin/leave-types/'.$id, ['name' => 'Cuti keluarga', 'active' => false])->assertSessionHasNoErrors();
        $this->get('/admin/leave-types')->assertInertia(fn (Assert $page) => $page->where('page', 'leave-types')->where('data.rows.total', 2));
        $this->assertDatabaseHas('leave_types', ['id' => $id, 'name' => 'Cuti keluarga', 'active' => false]);
        $this->post('/admin/leave-types', ['name' => 'Cuti tahunan', 'active' => true])->assertSessionHasErrors('name');
    }

    public function test_mobile_lists_active_types_and_keeps_the_selected_name_in_history(): void
    {
        User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $shift = Shift::create(['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0]);
        $date = today('Asia/Jakarta')->toDateString();
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => $date]);
        $id = DB::table('leave_types')->insertGetId(['name' => 'Cuti keluarga', 'active' => true]);
        $inactive = DB::table('leave_types')->insertGetId(['name' => 'Arsip cuti', 'active' => false]);
        $this->withToken($token)->getJson('/api/v1/requests/options')->assertOk()
            ->assertJsonCount(2, 'leave_types')->assertJsonPath('leave_types.0.id', $id)->assertJsonPath('leave_types.1.name', 'Cuti tahunan');

        $payload = ['type' => 'cuti', 'start_date' => $date, 'end_date' => $date, 'reason' => 'Keperluan keluarga'];
        $this->withHeader('Idempotency-Key', 'inactive-leave')->postJson('/api/v1/requests', [...$payload, 'details' => ['leave_type_id' => $inactive]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'LEAVE_TYPE_UNAVAILABLE');
        $this->withHeader('Idempotency-Key', 'active-leave')->postJson('/api/v1/requests', [...$payload, 'details' => ['leave_type_id' => $id, 'leave_type_name' => 'Nama palsu']])
            ->assertOk()->assertJsonPath('data.details.leave_type_id', $id)->assertJsonPath('data.details.leave_type_name', 'Cuti keluarga');

        DB::table('leave_types')->where('id', $id)->update(['name' => 'Nama baru', 'active' => false]);
        $this->getJson('/api/v1/requests/options')->assertJsonCount(1, 'leave_types');
        $this->getJson('/api/v1/requests')->assertJsonPath('data.0.details.leave_type_name', 'Cuti keluarga');
    }
}
