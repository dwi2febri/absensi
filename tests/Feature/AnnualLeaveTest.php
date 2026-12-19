<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use App\Services\AnnualLeaveService;
use App\Services\RequestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AnnualLeaveTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function leaveRequest(Employee $employee, User $approver, int $year, int $duration, string $status = 'submitted'): EmployeeRequest
    {
        return EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $approver->id, 'type' => 'cuti', 'status' => $status, 'start_date' => $year.'-06-01', 'end_date' => $year.'-06-05', 'duration' => $duration, 'reason' => 'Keperluan keluarga']);
    }

    public function test_initialize_grants_ten_days_to_all_employees_and_is_repeatable(): void
    {
        Employee::factory()->create();
        Employee::factory()->create(['active' => false]);

        $this->artisan('leave:initialize', ['year' => 2026])->assertExitCode(0);
        $this->artisan('leave:initialize', ['year' => 2026])->assertExitCode(0);

        $this->assertDatabaseCount('leave_balances', 2);
        $this->assertSame(2, DB::table('leave_balances')->where('year', 2026)->where('granted_days', 10)->where('days', 10)->count());
    }

    public function test_approval_initializes_missing_year_and_deducts_only_once(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $request = $this->leaveRequest($employee, $admin, 2026, 3);

        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect();
        $this->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertConflict();

        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'year' => 2026, 'granted_days' => 10, 'days' => 7]);
        $this->assertDatabaseCount('leave_ledger', 1);
        $this->assertDatabaseHas('leave_ledger', ['employee_request_id' => $request->id, 'change' => -3]);
    }

    public function test_unlimited_leave_is_eligible_for_approval_and_keeps_usage_when_the_limit_returns(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $request = $this->leaveRequest($employee, $admin, 2026, 12);
        $type = ['name' => 'Cuti tahunan', 'active' => true];

        $this->actingAs($admin)->put('/admin/leave-types/1', [...$type, 'unlimited' => true])->assertSessionHasNoErrors();
        $this->assertSame([$request->id], app(RequestService::class)->bulkApprovalCandidates($admin, collect([$request])));
        $this->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertRedirect();
        $this->getJson('/admin/employees/'.$employee->id.'/leave-balance?year=2026&by_type=1')
            ->assertOk()->assertJsonPath('data.0.unlimited', true)->assertJsonPath('data.0.used_days', 12);
        $this->assertDatabaseHas('leave_ledger', ['employee_request_id' => $request->id, 'change' => -12]);
        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'days' => 0, 'granted_days' => 10]);

        $this->put('/admin/leave-types/1', [...$type, 'unlimited' => false])->assertSessionHasNoErrors();
        $next = $this->leaveRequest($employee, $admin, 2026, 1);
        $this->assertSame([], app(RequestService::class)->bulkApprovalCandidates($admin, collect([$next])));
        $this->postJson('/admin/requests/'.$next->id.'/decision', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'LEAVE_BALANCE_INSUFFICIENT');
    }

    public function test_initializing_again_does_not_restore_used_leave(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 3), 'approved', null);

        $created = app(AnnualLeaveService::class)->initializeYear(2026);

        $this->assertSame(0, $created);
        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'year' => 2026, 'days' => 7]);
        $this->assertDatabaseCount('leave_ledger', 1);
    }

    public function test_each_year_has_independent_grant_and_usage(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 3), 'approved', null);

        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2027, 2), 'approved', null);

        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'year' => 2026, 'days' => 7]);
        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'year' => 2027, 'days' => 8]);
        $this->assertDatabaseCount('leave_balances', 2);
    }

    public function test_future_year_summary_uses_default_ten_without_writing_on_get(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->getJson('/admin/employees/'.$employee->id.'/leave-balance?year=2028')->assertOk()->assertExactJson(['data' => ['year' => 2028, 'granted_days' => 10, 'used_days' => 0, 'remaining_days' => 10, 'pending_days' => 0]]);

        $this->assertDatabaseCount('leave_balances', 0);
    }

    public function test_employee_directory_exposes_remaining_days_for_selected_year(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 3), 'approved', null);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees?leave_year=2026')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.leaveYear', 2026)->where('data.leaveBalances.'.$employee->id.'.granted_days', 10)->where('data.leaveBalances.'.$employee->id.'.used_days', 3)->where('data.leaveBalances.'.$employee->id.'.remaining_days', 7));
    }

    public function test_pending_and_rejected_requests_do_not_reduce_remaining_days(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 1), 'approved', null);
        $this->leaveRequest($employee, $admin, 2026, 3);
        $this->leaveRequest($employee, $admin, 2026, 4, 'rejected');

        $summary = app(AnnualLeaveService::class)->summaries([$employee->id], 2026)[$employee->id];

        $this->assertSame(['year' => 2026, 'granted_days' => 10, 'used_days' => 1, 'remaining_days' => 9, 'pending_days' => 3], $summary);
    }

    public function test_leave_types_have_separate_balances_and_follow_master_grants(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $type = DB::table('leave_types')->insertGetId(['name' => 'Cuti keluarga', 'active' => true]);
        $special = $this->leaveRequest($employee, $admin, 2026, 3);
        $special->update(['details' => ['leave_type_id' => $type]]);
        app(RequestService::class)->decide($admin, $special, 'approved', null);
        $balance = '/admin/employees/'.$employee->id.'/leave-balance';

        $this->actingAs($admin)->getJson($balance.'?year=2026&by_type=1')
            ->assertJsonPath('data.0.leave_type_id', $type)
            ->assertJsonPath('data.0.granted_days', 10)
            ->assertJsonPath('data.0.used_days', 3)
            ->assertJsonPath('data.0.remaining_days', 7)
            ->assertJsonPath('data.1.leave_type_id', 1)
            ->assertJsonPath('data.1.used_days', 0)
            ->assertJsonPath('data.1.remaining_days', 10);

        $this->put('/admin/leave-types/'.$type, ['name' => 'Cuti keluarga', 'active' => true, 'default_days' => 6])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson($balance.'?year=2026&by_type=1')
            ->assertJsonPath('data.0.granted_days', 6)->assertJsonPath('data.0.remaining_days', 3);

        $tooLong = $this->leaveRequest($employee, $admin, 2026, 4);
        $tooLong->update(['details' => ['leave_type_id' => $type]]);
        $this->postJson('/admin/requests/'.$tooLong->id.'/decision', ['decision' => 'approved'])->assertUnprocessable();

        $this->put($balance, ['year' => 2026, 'leave_type_id' => $type, 'days' => 8])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/requests/'.$tooLong->id.'/decision', ['decision' => 'approved'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'leave_type_id' => $type, 'granted_days' => 8, 'days' => 1]);

        $this->withoutVite()->get('/admin/requests?selected_request='.$tooLong->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.leave_balance.remaining_days', 1));
        app('auth')->forgetGuards();
        $token = User::findOrFail($employee->user_id)->createToken('Android', ['mobile'], now()->addDay())->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/me/leave-balance?year=2026&by_type=1')
            ->assertOk()->assertJsonPath('data.0.granted_days', 8)->assertJsonPath('data.0.used_days', 7)->assertJsonPath('data.0.remaining_days', 1);
    }

    public function test_adjusting_grant_preserves_approved_usage(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 3), 'approved', null);

        $this->actingAs($admin)->put('/admin/employees/'.$employee->id.'/leave-balance', ['year' => 2026, 'days' => 12])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'year' => 2026, 'granted_days' => 12, 'days' => 9]);
        $this->assertDatabaseCount('leave_ledger', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.balance']);
    }

    public function test_grant_cannot_be_lower_than_leave_already_used(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(RequestService::class)->decide($admin, $this->leaveRequest($employee, $admin, 2026, 3), 'approved', null);

        $this->actingAs($admin)->put('/admin/employees/'.$employee->id.'/leave-balance', ['year' => 2026, 'days' => 2])->assertSessionHasErrors('days');

        $this->assertDatabaseHas('leave_balances', ['employee_id' => $employee->id, 'granted_days' => 10, 'days' => 7]);
    }

    public function test_admin_outside_office_scope_cannot_read_or_adjust_balance(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm']);
        $own = Office::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $own->id]);

        $this->actingAs($admin)->getJson('/admin/employees/'.$employee->id.'/leave-balance?year=2026')->assertForbidden();
        $this->put('/admin/employees/'.$employee->id.'/leave-balance', ['year' => 2026, 'days' => 20])->assertForbidden();

        $this->assertDatabaseCount('leave_balances', 0);
    }

    public function test_mobile_balance_uses_logged_in_employee_not_client_id(): void
    {
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        DB::table('leave_balances')->insert(['employee_id' => $other->id, 'year' => 2026, 'days' => 1]);
        $token = User::findOrFail($employee->user_id)->createToken('iPhone', ['mobile'], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me/leave-balance?year=2026&employee_id='.$other->id)->assertOk()->assertJsonPath('data.remaining_days', 10)->assertJsonPath('data.granted_days', 10);
    }

    public function test_initialize_uses_jakarta_year_at_new_year_boundary(): void
    {
        Employee::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:01:00', 'Asia/Jakarta'));

        $this->artisan('leave:initialize')->assertExitCode(0);

        $this->assertDatabaseHas('leave_balances', ['year' => 2027, 'granted_days' => 10, 'days' => 10]);
        $this->assertDatabaseCount('leave_balances', 1);
    }

    public function test_migration_keeps_legacy_usage_in_the_correct_balance(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $migration = require database_path('migrations/2026_12_11_065958_add_type_entitlements_to_leave_balances.php');
        $migration->down();

        $type = DB::table('leave_types')->insertGetId(['name' => 'Cuti keluarga', 'active' => true]);
        $special = $this->leaveRequest($employee, $admin, 2026, 3, 'approved');
        $special->update(['details' => ['leave_type_id' => $type]]);
        $this->leaveRequest($employee, $admin, 2026, 2, 'approved');
        $balanceId = DB::table('leave_balances')->insertGetId([
            'employee_id' => $employee->id, 'year' => 2026, 'granted_days' => 10, 'days' => 5,
        ]);
        DB::table('leave_ledger')->insert(['leave_balance_id' => $balanceId, 'employee_request_id' => $special->id, 'change' => -3]);

        $migration->up();

        $balances = collect(app(AnnualLeaveService::class)->summariesByType([$employee->id], 2026)[$employee->id])->keyBy('leave_type_id');
        $this->assertSame(8, $balances[1]['remaining_days']);
        $this->assertSame(7, $balances[$type]['remaining_days']);
        $this->assertDatabaseHas('leave_ledger', ['employee_request_id' => $special->id, 'change' => -3]);
    }
}
