<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use App\Services\AdminAccessSettings;
use App\Services\RequestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApprovalFlowActivationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_head_office_flow_is_initially_inactive_and_added_to_legacy_settings(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $legacy = ['id' => 'legacy', 'name' => 'Alur lama', 'applicant' => 'position', 'position' => 'Satpam', 'steps' => ['Admin SDM'], 'active' => false];
        DB::table('application_settings')->updateOrInsert(['key' => 'admin_access'], ['value' => json_encode(['approval_flows' => ['legacy' => $legacy]])]);
        $this->actingAs($admin)->get('/admin/users?users_tab=approvals')->assertInertia(fn (Assert $page) => $page
            ->where('data.adminSettings.approval_flows.head-office.name', 'Pegawai Kantor Pusat')
            ->where('data.adminSettings.approval_flows.head-office.applicant', 'head_office')
            ->where('data.adminSettings.approval_flows.head-office.steps', ['Admin SDM'])
            ->where('data.adminSettings.approval_flows.head-office.active', false)
            ->where('data.adminSettings.approval_flows.legacy.name', 'Alur lama'));
    }

    public function test_super_admin_can_toggle_and_edit_head_office_flow_without_losing_status(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => true])->assertRedirect()->assertSessionHasNoErrors();
        $settings = app(AdminAccessSettings::class);
        $this->assertTrue($settings->values()['approval_flows']['head-office']['active']);
        $this->put('/admin/user-settings', ['section' => 'approval_flows', 'id' => 'head-office', 'name' => 'Kantor Pusat revisi', 'applicant' => 'head_office', 'steps' => ['Admin SDM']])->assertSessionHasNoErrors();
        $this->assertTrue($settings->values()['approval_flows']['head-office']['active']);
        $this->assertSame(['Admin SDM'], $settings->values()['approval_flows']['head-office']['steps']);
        $this->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($settings->values()['approval_flows']['head-office']['active']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval-flow.status', 'subject' => 'head-office']);
    }

    public function test_status_updates_require_super_admin_existing_flow_and_valid_boolean(): void
    {
        $payload = ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => true];
        $this->put('/admin/user-settings', $payload)->assertRedirect('/login');
        foreach (['pegawai', 'admin', 'admin_sdm'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->put('/admin/user-settings', $payload)->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->put('/admin/user-settings', [...$payload, 'id' => 'default'])->assertNotFound();
        $this->put('/admin/user-settings', [...$payload, 'active' => 'invalid'])->assertSessionHasErrors('active');
        $this->assertFalse(app(AdminAccessSettings::class)->values()['approval_flows']['head-office']['active']);
    }

    public function test_active_head_office_flow_applies_only_to_new_head_office_requests(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $headOffice = Employee::factory()->create(['office_id' => Office::factory()->create(['type' => 'KP'])->id]);
        $branch = Employee::factory()->create();
        $service = app(RequestService::class);
        $data = ['type' => 'izin', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'reason' => 'Keperluan keluarga', 'details' => ['approval_flow' => ['id' => 'forged']]];
        $old = $service->submit($headOffice, $data);
        $this->assertArrayNotHasKey('approval_flow', $old->details);
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => true])->assertSessionHasNoErrors();
        $data['start_date'] = $data['end_date'] = '2026-12-22';
        $current = $service->submit($headOffice, $data);
        $this->assertSame($sdm->id, $current->approver_id);
        $otherSdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $this->assertTrue($otherSdm->can('decide', $current));
        $this->assertSame('head-office', $current->details['approval_flow']['id']);
        $this->assertArrayNotHasKey('approval_flow', $service->submit($branch, $data)->details);
        $this->assertArrayNotHasKey('approval_flow', $old->fresh()->details);
        $this->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => false])->assertSessionHasNoErrors();
        $this->assertSame('head-office', $current->fresh()->details['approval_flow']['id']);
        $this->assertSame('approved', $service->decide($sdm, $current, 'approved', null)->status);
    }

    public function test_active_two_stage_flow_waits_for_each_approver_even_after_deactivation(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $role = DB::table('admin_roles')->insertGetId(['name' => 'Kantor Cabang', 'base_role' => 'admin']);
        $branchAdmin = User::factory()->create(['role' => 'admin', 'admin_role_id' => $role, 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $branchAdmin->id, 'office_id' => $employee->office_id]);
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'approval_flows', 'name' => 'Satpam aktif', 'applicant' => 'position', 'position' => 'Satpam', 'steps' => ['Kantor Cabang', 'Admin SDM'], 'active' => true])->assertSessionHasNoErrors();
        $service = app(RequestService::class);
        $request = $service->submit($employee, ['type' => 'izin', 'start_date' => '2026-12-22', 'end_date' => '2026-12-22', 'reason' => 'Izin', 'details' => []]);
        $this->assertSame($branchAdmin->id, $request->approver_id);
        $this->assertFalse($sdm->can('decide', $request));
        $this->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => $request->details['approval_flow']['id'], 'active' => false])->assertSessionHasNoErrors();
        $this->actingAs($branchAdmin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect()->assertSessionHasNoErrors();
        $request->refresh();
        $this->assertSame('submitted', $request->status);
        $this->assertSame($sdm->id, $request->approver_id);
        $this->assertSame(1, $request->details['approval_flow']['stage']);
        $this->assertFalse($branchAdmin->can('decide', $request));
        $this->assertSame('approved', $service->decide($sdm, $request, 'approved', null)->status);
        $this->assertDatabaseCount('approval_actions', 2);
    }

    public function test_stage_approval_does_not_deduct_leave_until_final_sdm_decision(): void
    {
        $employee = Employee::factory()->create();
        $first = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $first->id,
            'type' => 'cuti', 'status' => 'submitted', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'duration' => 1, 'reason' => 'Cuti',
            'details' => ['approval_flow' => ['id' => 'snapshot', 'steps' => ['Kantor Cabang', 'Admin SDM'], 'approver_ids' => [$first->id, $sdm->id], 'stage' => 0]],
        ]);
        $service = app(RequestService::class);
        $this->assertSame([$request->id], $service->bulkApprovalCandidates($first, collect([$request])));
        $this->actingAs($first)->post('/admin/requests/approve-all', ['confirmed' => true, 'request_ids' => [$request->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('submitted', $request->fresh()->status);
        $this->assertDatabaseCount('leave_ledger', 0);
        $service->decide($sdm, $request->fresh(), 'approved', null);
        $this->assertDatabaseHas('leave_ledger', ['employee_request_id' => $request->id, 'change' => -1]);
        $this->assertDatabaseCount('leave_ledger', 1);
    }

    public function test_flow_approvers_cannot_change_other_settings_or_approve_outside_scope(): void
    {
        $employee = Employee::factory()->create();
        $first = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $first->id,
            'type' => 'izin', 'status' => 'submitted', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'duration' => 1, 'reason' => 'Izin',
            'details' => ['approval_flow' => ['id' => 'snapshot', 'steps' => ['Kantor Cabang', 'Admin SDM'], 'approver_ids' => [$first->id, $sdm->id], 'stage' => 0]],
        ]);
        $this->actingAs($first)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertForbidden();
        DB::table('user_offices')->insert(['user_id' => $first->id, 'office_id' => $employee->office_id]);
        $this->put('/admin/user-settings', ['section' => 'approval_flow_status', 'id' => 'head-office', 'active' => true])->assertForbidden();
        $this->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'rejected', 'note' => 'Perlu dilengkapi'])->assertRedirect();
        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertSame($first->id, $request->fresh()->approver_id);
    }

    public function test_inactive_and_out_of_scope_admins_are_not_selected_for_active_flows(): void
    {
        $employee = Employee::factory()->create(['position' => 'Satpam']);
        $role = DB::table('admin_roles')->insertGetId(['name' => 'Kantor Cabang', 'base_role' => 'admin']);
        $inactive = User::factory()->create(['role' => 'admin', 'admin_role_id' => $role, 'active' => false, 'all_offices' => true]);
        User::factory()->create(['role' => 'admin', 'admin_role_id' => $role, 'all_offices' => false]);
        User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $settings = app(AdminAccessSettings::class);
        $settings->save('approval_flows', ['id' => 'satpam', 'name' => 'Satpam', 'applicant' => 'position', 'position' => 'Satpam', 'steps' => ['Kantor Cabang', 'Admin SDM'], 'active' => true], 'satpam');
        $this->assertNull(app(RequestService::class)->approver($employee, 'izin'));
        $inactive->update(['active' => true]);
        $this->assertSame($inactive->id, app(RequestService::class)->approver($employee, 'izin')->id);
    }
}
