<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Access;
use App\Services\AdminAccessSettings;
use App\Services\RequestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminAccessSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_super_admin_configures_visible_menus_without_changing_permissions(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'menus', 'role' => 'admin', 'menus' => ['attendance']])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($monitor)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('visibleMenus', ['dashboard', 'attendance']));
        $this->assertFalse(Access::admin($monitor));
        $this->get('/admin/users')->assertForbidden();
        $this->actingAs($admin)->get('/admin/users?users_tab=approvals')->assertInertia(fn (Assert $page) => $page->where('filters.users_tab', 'approvals')->where('data.adminSettings.approvals.cuti', 'admin_sdm'));
        $this->put('/admin/user-settings', ['section' => 'menus', 'role' => 'super_admin', 'menus' => []])->assertSessionHasErrors('role');
        $this->put('/admin/user-settings', ['section' => 'menus', 'role' => 'admin', 'menus' => ['forged']])->assertSessionHasErrors('menus.0');
    }

    public function test_menu_matrix_saves_all_roles_and_rejects_unknown_roles(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $roleId = DB::table('admin_roles')->insertGetId(['name' => 'Kantor Cabang', 'base_role' => 'admin']);
        $matrix = ['admin' => ['attendance'], 'admin_sdm' => ['requests'], 'custom:'.$roleId => []];
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'menus', 'menu_matrix' => $matrix])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['dashboard'], app(AdminAccessSettings::class)->values()['menus']['custom:'.$roleId]);
        $this->assertSame(['dashboard', 'requests'], app(AdminAccessSettings::class)->values()['menus']['admin_sdm']);
        $matrix['super_admin'] = [];
        $this->put('/admin/user-settings', ['section' => 'menus', 'menu_matrix' => $matrix])->assertSessionHasErrors('menu_matrix');
    }

    public function test_super_admin_can_add_and_edit_inactive_approval_flows(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $payload = ['section' => 'approval_flows', 'name' => 'Alur Satpam', 'applicant' => 'position', 'position' => 'Satpam', 'steps' => ['Kantor Cabang', 'Admin SDM']];
        $this->actingAs($admin)->put('/admin/user-settings', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $settings = app(AdminAccessSettings::class);
        $flow = collect($settings->values()['approval_flows'])->firstWhere('name', 'Alur Satpam');
        $this->assertNotNull($flow);
        $this->assertFalse($flow['active']);
        $this->put('/admin/user-settings', [...$payload, 'id' => $flow['id'], 'name' => 'Satpam revisi', 'steps' => ['Kantor Wilayah', 'Admin SDM']])->assertSessionHasNoErrors();
        $this->assertSame(['Kantor Wilayah', 'Admin SDM'], $settings->values()['approval_flows'][$flow['id']]['steps']);
        $this->assertCount(4, $settings->values()['approval_flows']);
        $this->get('/admin/users?users_tab=approvals')->assertInertia(fn (Assert $page) => $page->where('data.adminSettings.approval_flows.'.$flow['id'].'.name', 'Satpam revisi'));
        $this->put('/admin/user-settings', [...$payload, 'active' => 'invalid'])->assertSessionHasErrors('active');
        $this->put('/admin/user-settings', [...$payload, 'steps' => ['Kantor Cabang']])->assertSessionHasErrors('steps');
        $this->put('/admin/user-settings', [...$payload, 'steps' => ['Palsu', 'Admin SDM']])->assertSessionHasErrors('steps.0');
        $this->put('/admin/user-settings', [...$payload, 'id' => 'default'])->assertNotFound();
        $monitor = User::factory()->create(['role' => 'admin']);
        $this->actingAs($monitor)->put('/admin/user-settings', $payload)->assertForbidden();
        $this->assertSame('admin_sdm', $settings->values()['approvals']['cuti']);
    }

    public function test_approval_position_options_are_distinct_active_employee_positions(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->count(2)->create(['position' => 'Satpam']);
        Employee::factory()->create(['position' => 'Kepala Cabang']);
        Employee::factory()->create(['position' => 'Jabatan Nonaktif', 'active' => false]);
        $this->actingAs($admin)->get('/admin/users?users_tab=approvals')->assertInertia(fn (Assert $page) => $page
            ->where('data.positionOptions', ['Kepala Cabang', 'Satpam']));
    }

    public function test_settings_and_account_provisioning_are_super_admin_only(): void
    {
        foreach (['pegawai', 'admin', 'admin_sdm'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->put('/admin/user-settings', ['section' => 'menus', 'role' => 'admin', 'menus' => []])->assertForbidden();
            $this->post('/admin/office-admins')->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['username' => 'kc001']);
    }

    public function test_office_accounts_are_scoped_and_repeated_provisioning_preserves_passwords(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        for ($number = 1; $number <= 28; $number++) {
            Office::factory()->create(['code' => sprintf('%03d000', $number), 'type' => 'KC']);
        }
        for ($number = 1; $number <= 4; $number++) {
            Office::factory()->create(['code' => sprintf('000%03d', $number), 'type' => 'KW']);
        }
        $branchId = DB::table('branches')->insertGetId(['code' => '001', 'name' => 'Cabang Utama']);
        $office = Office::where('code', '001000')->firstOrFail();
        $office->update(['branch_id' => $branchId]);
        $cashOffice = Office::factory()->create(['code' => '001001', 'type' => 'KK', 'branch_id' => $branchId]);
        $this->actingAs($admin)->post('/admin/office-admins')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(32, User::whereNotNull('admin_role_id')->count());
        $account = User::where('username', 'kc001')->firstOrFail();
        $office = Office::where('code', '001000')->firstOrFail();
        $this->assertTrue(Hash::check('bkkjtg123', $account->password));
        $this->assertFalse((bool) $account->all_offices);
        $this->assertEqualsCanonicalizing([$office->id, $cashOffice->id], Access::officeIds($account));
        $this->assertCount(1, Access::officeIds(User::where('username', 'kw001')->firstOrFail()));
        $account->update(['password' => 'changed-password-123']);
        $this->post('/admin/office-admins')->assertRedirect();
        $this->assertTrue(Hash::check('changed-password-123', $account->fresh()->password));
        $this->assertSame(32, User::whereNotNull('admin_role_id')->count());
        $this->assertDatabaseHas('admin_roles', ['name' => 'Kantor Cabang']);
        $this->assertDatabaseHas('admin_roles', ['name' => 'Kantor Wilayah']);
    }

    public function test_inactive_office_flows_keep_all_new_requests_with_active_sdm(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true, 'active' => false]);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $employee = Employee::factory()->create();
        $service = app(RequestService::class);
        $this->assertSame($sdm->id, $service->approver($employee)->id);
        $roleId = DB::table('admin_roles')->insertGetId(['name' => 'Kantor Cabang', 'base_role' => 'admin']);
        $other = User::factory()->create(['role' => 'admin', 'admin_role_id' => $roleId, 'all_offices' => false]);
        $target = User::factory()->create(['role' => 'admin', 'admin_role_id' => $roleId, 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $target->id, 'office_id' => $employee->office_id]);
        $approvals = array_fill_keys(array_keys(AdminAccessSettings::REQUESTS), 'admin_sdm');
        $approvals['izin'] = 'custom:'.$roleId;
        $this->actingAs($admin)->put('/admin/user-settings', ['section' => 'approvals', 'approvals' => $approvals])->assertSessionHasErrors('approvals.izin');
        app(AdminAccessSettings::class)->save('approvals', $approvals);
        $request = $service->submit($employee, ['type' => 'izin', 'start_date' => '2026-12-22', 'end_date' => '2026-12-22', 'reason' => 'Keperluan keluarga', 'details' => []]);
        $this->assertSame($sdm->id, $request->approver_id);
        $this->assertSame('submitted', $request->status);
        $this->assertFalse($target->can('decide', $request));
        $this->assertTrue($sdm->can('decide', $request));
        $this->assertFalse($other->can('decide', $request));
        $target->update(['active' => false]);
        $this->assertSame($sdm->id, $service->approver($employee, 'izin')->id);
        $approvals['izin'] = 'custom:999999';
        $this->put('/admin/user-settings', ['section' => 'approvals', 'approvals' => $approvals])->assertSessionHasErrors('approvals.izin');

    }
}
