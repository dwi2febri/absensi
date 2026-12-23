<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Access;
use App\Services\EmployeeDirectory;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_users_are_ordered_by_creation_time_with_continuous_pagination(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin', 'created_at' => '2025-01-01 00:00:00']);
        $accounts = [];
        for ($day = 1; $day <= 22; $day++) {
            $accounts[] = User::factory()->create(['role' => 'admin', 'name' => sprintf('User %02d', 23 - $day), 'created_at' => sprintf('2026-01-%02d 08:00:00', $day)]);
        }
        $this->actingAs($admin)->get('/admin/users')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.from', 1)->where('data.rows.data.0.id', $admin->id)->where('data.rows.data.1.id', $accounts[0]->id));
        $this->get('/admin/users?page=2')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.from', 21)->where('data.rows.data.0.id', $accounts[19]->id)->where('data.rows.data.2.id', $accounts[21]->id));
    }

    public function test_admin_creates_only_read_only_admin_accounts_and_audits_without_password(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $payload = ['name' => 'Admin pemantau', 'username' => 'monitor', 'email' => 'monitor@example.test', 'password' => 'monitor-password-123', 'password_confirmation' => 'monitor-password-123'];
        $this->actingAs($admin)->post('/admin/users', [...$payload, 'role' => 'super_admin'])->assertForbidden();
        $this->post('/admin/users', [...$payload, 'role' => 'admin', 'all_offices' => false])->assertRedirect();
        $monitor = User::where('username', 'monitor')->firstOrFail();
        $this->assertSame('admin', $monitor->role);
        $this->assertTrue($monitor->all_offices);
        $this->assertTrue(Hash::check($payload['password'], $monitor->password));
        $audit = DB::table('audit_logs')->where('action', 'user.create')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('password', $audit->changes);
        $this->get('/admin/users')->assertInertia(fn (Assert $page) => $page->component('Admin')->where('data.rows.total', 2));
        $this->get('/admin/audit-logs')->assertInertia(fn (Assert $page) => $page->component('Admin')->where('data.rows.total', 1)->where('data.rows.data.0.action', 'user.create'));
        $this->actingAs($monitor)->get('/admin')->assertOk();
        $this->get('/admin/users')->assertForbidden();
        $this->post('/admin/users', $payload)->assertForbidden();
        $this->post('/admin/offices', [])->assertForbidden();
        $this->post('/admin/leave-types', [])->assertForbidden();
        $this->actingAs($admin)->patch('/admin/users/'.$monitor->id.'/active')->assertRedirect();
        $this->actingAs($monitor->fresh())->get('/admin')->assertForbidden();
    }

    public function test_failed_login_audit_respects_office_scope_and_keeps_credentials_private(): void
    {
        $this->withoutVite();
        config(['services.employee_sso.enabled' => false]);
        $employee = Employee::factory()->create();
        $otherEmployee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);

        foreach ([$employee->nip, $otherEmployee->nip, 'unknown-user'] as $identifier) {
            $this->postJson('/api/v1/auth/login', [
                'login' => $identifier,
                'password' => 'wrong-credential-for-test',
                'device' => ['device_id' => 'device-test', 'name' => 'Android test', 'platform' => 'android'],
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', ['login' => $employee->nip])->assertUnprocessable();

        $this->assertStringNotContainsString('wrong-credential-for-test', DB::table('audit_logs')->where('action', 'auth.login_failed')->pluck('changes')->implode(' '));
        $this->actingAs($admin)->get('/admin/audit-logs')->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 0));
        $this->get('/admin/audit-logs?audit_tab=failed')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)
            ->where('data.rows.data.0.subject', $employee->nip)
            ->where('data.rows.data.0.changes.code', 'INVALID_CREDENTIALS')
            ->where('data.rows.data.0.changes.device_name', 'Android test')
            ->where('data.rows.data.0.changes.platform', 'android'));
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->get('/admin/audit-logs?audit_tab=failed')->assertInertia(fn (Assert $page) => $page
            ->where('data.tab', 'failed')
            ->where('data.rows.total', 4)
            ->where('data.rows.data.0.changes.code', 'LOGIN_INPUT_INVALID'));
    }

    public function test_scoped_admin_cannot_grant_more_offices_or_manage_another_admins_accounts(): void
    {
        $this->withoutVite();
        $office = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $other = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($admin)->post('/admin/users', ['name' => 'Pemantau lokal', 'username' => 'local-monitor', 'email' => 'local@example.test', 'password' => 'monitor-password-123', 'password_confirmation' => 'monitor-password-123', 'all_offices' => true])->assertRedirect();
        $monitor = User::where('username', 'local-monitor')->firstOrFail();
        $this->assertFalse($monitor->all_offices);
        $this->assertSame([$office->id], Access::officeIds($monitor));
        $this->patch('/admin/users/'.$other->id.'/active')->assertForbidden();
        $this->patch('/admin/users/'.$admin->id.'/active')->assertForbidden();
        $this->get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2));
    }

    public function test_only_super_admin_can_create_an_admin_sdm_account(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $payload = ['name' => 'Admin baru', 'username' => 'sdm-baru', 'email' => 'sdm-baru@example.test', 'password' => 'admin-password-123', 'password_confirmation' => 'admin-password-123', 'role' => 'admin_sdm'];

        $this->actingAs($admin)->post('/admin/users', $payload)->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => $payload['username']]);

        $this->actingAs($super)->post('/admin/users', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $user = User::where('username', $payload['username'])->firstOrFail();
        $this->assertSame('admin_sdm', $user->role);
        $this->assertTrue($user->all_offices);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.create', 'subject' => (string) $user->id, 'user_id' => $super->id]);
    }

    public function test_head_and_regional_offices_are_filterable_independently_of_branches(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $head = Office::factory()->create(['code' => '000000', 'name' => 'Kantor Pusat', 'type' => 'KP', 'branch_id' => null]);
        $region = Office::factory()->create(['code' => '000002', 'name' => 'Kantor Wilayah Solo Raya', 'type' => 'KW', 'branch_id' => null]);
        $employee = Employee::factory()->create(['office_id' => $head->id]);
        Employee::factory()->create(['office_id' => $region->id]);
        $filters = ['branch_id' => -$head->id, 'from' => '2026-11-30', 'to' => '2026-11-30'];
        $this->assertSame([$head->id], app(ReportService::class)->offices($admin, $filters));
        $directory = app(EmployeeDirectory::class)->data($admin, $filters);
        $this->assertSame([$employee->id], $directory['rows']->pluck('id')->all());
        $this->actingAs($admin)->get('/admin/requests?branch_id=-'.$head->id)->assertInertia(fn (Assert $page) => $page->has('branches', 2)->where('branches.0.id', -$head->id)->where('branches.1.id', -$region->id));
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->assertSame([], app(ReportService::class)->offices($scoped, $filters));
    }
}
