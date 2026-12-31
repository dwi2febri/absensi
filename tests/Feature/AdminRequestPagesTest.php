<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminRequestPagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function requestFor(User $admin, Employee $employee, string $type, string $from, string $to): EmployeeRequest
    {
        return EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id, 'approver_id' => $admin->id,
            'type' => $type, 'status' => 'submitted', 'start_date' => $from, 'end_date' => $to,
            'duration' => 1, 'reason' => 'Pengajuan uji.',
        ]);
    }

    public function test_cash_office_requests_claims_and_overtime_include_the_request_offices_parent_branch(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['code' => '001', 'name' => 'Kc. Contoh']);
        $office = Office::factory()->create(['type' => 'KK', 'branch_id' => $branch->id, 'name' => 'KanKas Contoh']);
        $employee = Employee::factory()->create(['office_id' => $office->id]);
        $requests = [];
        foreach (['requests' => 'izin', 'claims' => 'klaim', 'overtime' => 'lembur'] as $page => $type) {
            $requests[$page] = $this->requestFor($admin, $employee, $type, '2026-12-31', '2026-12-31');
        }
        $employee->update(['office_id' => Office::factory()->create()->id]);

        foreach ($requests as $page => $request) {
            $this->actingAs($admin)->get('/admin/'.$page.'?selected_request='.$request->id)->assertOk()
                ->assertInertia(fn (Assert $view) => $view
                    ->where('data.rows.data.0.office_id', $office->id)
                    ->where('data.rows.data.0.branch_name', 'Kc. Contoh'));
        }
    }

    public function test_non_cash_office_request_does_not_repeat_its_branch_name(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $request = $this->requestFor($admin, $employee, 'izin', '2026-12-31', '2026-12-31');

        $this->actingAs($admin)->get('/admin/requests?selected_request='.$request->id)->assertOk()
            ->assertInertia(fn (Assert $view) => $view->where('data.rows.data.0.branch_name', null));
    }

    public function test_approval_history_includes_timezone_and_matches_the_actual_decision_time_in_wib(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:11:00', 'Asia/Jakarta'));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $request = $this->requestFor($admin, $employee, 'sakit', '2026-12-25', '2026-12-25');
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:15:37', 'Asia/Jakarta'));

        $this->actingAs($admin)->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/admin/requests?selected_request='.$request->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.data.0.created_at', '2026-12-26T02:11:00.000000Z')
            ->where('data.actions.0.decision', 'approved')
            ->where('data.actions.0.created_at', '2026-12-26T02:15:37+00:00')
            ->where('data.actions.0.updated_at', '2026-12-26T02:15:37+00:00'));

        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $request->id, 'created_at' => '2026-12-26 02:15:37']);
    }

    public function test_existing_decision_history_preserves_utc_dates_and_missing_timestamps(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $request = $this->requestFor($admin, $employee, 'sakit', '2026-12-25', '2026-12-25');
        DB::table('approval_actions')->insert([
            ['employee_request_id' => $request->id, 'user_id' => $admin->id, 'decision' => 'approved', 'note' => 'Riwayat lama', 'created_at' => '2026-12-25 23:59:17', 'updated_at' => null],
            ['employee_request_id' => $request->id, 'user_id' => $admin->id, 'decision' => 'submitted', 'note' => 'Waktu tidak tersedia', 'created_at' => null, 'updated_at' => null],
        ]);

        $this->actingAs($admin)->get('/admin/requests?selected_request='.$request->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('data.actions', 2)->where('data.actions.0.created_at', null)->where('data.actions.0.updated_at', null)
            ->where('data.actions.1.created_at', '2026-12-25T23:59:17+00:00')->where('data.actions.1.updated_at', null)
            ->where('data.actions.1.note', 'Riwayat lama'));

        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $request->id, 'created_at' => '2026-12-25 23:59:17']);
    }

    public function test_admin_can_move_pending_requests_to_maternity_leave_without_approving_them(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $leaveType = DB::table('leave_types')->insertGetId(['name' => 'Cuti Melahirkan', 'default_days' => 90, 'active' => true]);
        $first = $this->requestFor($admin, $employee, 'cuti', '2026-12-07', '2026-12-31');
        $second = $this->requestFor($admin, $employee, 'cuti', '2027-01-01', '2027-03-06');
        $first->update(['duration' => 21, 'details' => ['leave_type_id' => 1, 'leave_type_name' => 'Cuti tahunan', 'ruang_hadir_id' => 'RH-1']]);
        $second->update(['duration' => 53]);
        $this->withoutVite()->actingAs($admin);

        foreach ([$first, $second] as $item) {
            $this->patch(route('requests.leave-type.update', $item), ['leave_type_id' => $leaveType])->assertRedirect();
            $this->assertDatabaseHas('employee_requests', [
                'id' => $item->id, 'status' => 'submitted', 'duration' => $item->duration,
                'start_date' => $item->start_date, 'end_date' => $item->end_date,
                'details->leave_type_id' => $leaveType, 'details->leave_type_name' => 'Cuti Melahirkan',
            ]);
        }

        $this->assertSame('RH-1', $first->fresh()->details['ruang_hadir_id']);
        $this->assertDatabaseCount('leave_ledger', 0);
        $this->assertDatabaseCount('approval_actions', 0);
        $this->get('/admin/requests?selected_request='.$second->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.data.0.can_change_leave_type', true)
            ->where('data.rows.data.0.leave_balance.granted_days', 90)
            ->where('data.rows.data.0.leave_balance.remaining_days', 90));
        $this->get('/admin/requests?approval_blocked=1')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.bulkApprovalBlockedCount', 0));
    }

    public function test_leave_type_changes_reject_requests_outside_scope_and_decided_requests(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $employee = Employee::factory()->create();
        $request = $this->requestFor($admin, $employee, 'cuti', '2026-12-07', '2026-12-07');
        $leaveType = DB::table('leave_types')->insertGetId(['name' => 'Cuti Melahirkan', 'default_days' => 90, 'active' => true]);
        $url = route('requests.leave-type.update', $request);

        $this->actingAs($admin)->patch($url, ['leave_type_id' => $leaveType])->assertForbidden();
        DB::table('user_offices')->insert(['office_id' => $employee->office_id, 'user_id' => $admin->id]);
        $request->update(['status' => 'approved']);
        $this->patchJson($url, ['leave_type_id' => $leaveType])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');

        $this->assertNull($request->fresh()->details);
    }

    public function test_request_pages_separate_types_and_default_to_all_dates(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        foreach (['cuti', 'sakit', 'izin', 'koreksi', 'klaim', 'lembur'] as $type) {
            $this->requestFor($admin, $employee, $type, '2025-01-01', '2025-01-01');
        }
        foreach (['requests' => 4, 'claims' => 1, 'overtime' => 1] as $page => $total) {
            $this->actingAs($admin)->get('/admin/'.$page)->assertOk()->assertInertia(fn (Assert $response) => $response
                ->where('page', $page)->where('filters.from', null)->where('filters.to', null)
                ->where('data.rows.total', $total)->where('requestNotifications.counts.'.$page, $total));
        }
        $this->get('/admin/overtime')->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.type', 'lembur'));
        $this->get('/admin/claims')->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.type', 'klaim'));
    }

    public function test_date_filters_include_overlapping_periods_and_accept_one_sided_ranges(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        foreach (['requests' => 'cuti', 'claims' => 'klaim', 'overtime' => 'lembur'] as $page => $type) {
            $overlap = $this->requestFor($admin, $employee, $type, '2026-12-01', '2026-12-05');
            $this->requestFor($admin, $employee, $type, '2026-11-01', '2026-11-02');
            $this->requestFor($admin, $employee, $type, '2026-12-10', '2026-12-11');
            $this->actingAs($admin)->get('/admin/'.$page.'?from=2026-12-03&to=2026-12-04')
                ->assertOk()->assertInertia(fn (Assert $response) => $response->where('data.rows.total', 1)->where('data.rows.data.0.id', $overlap->id));
            $this->get('/admin/'.$page.'?to=2026-12-04')->assertOk()
                ->assertInertia(fn (Assert $response) => $response->where('data.rows.total', 2));
            $this->get('/admin/'.$page.'?from=2026-12-03')->assertOk()
                ->assertInertia(fn (Assert $response) => $response->where('data.rows.total', 2));
            $this->get('/admin/'.$page.'?from=2026-12-05&to=2026-12-01')->assertSessionHasErrors('to');
        }
    }

    public function test_overtime_remains_scoped_to_the_admin_offices(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $own = Employee::factory()->create();
        $outside = Employee::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $own->office_id]);
        $visible = $this->requestFor($admin, $own, 'lembur', '2026-12-01', '2026-12-01');
        $this->requestFor($admin, $outside, 'lembur', '2026-12-01', '2026-12-01');
        $this->actingAs($admin)->get('/admin/overtime')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.id', $visible->id)->where('requestNotifications.counts.overtime', 1));
    }

    public function test_apply_absence_request_updates_the_report_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 19:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-03', 'status' => 'hadir', 'check_in_at' => null,
            'check_out_at' => '2026-12-03 09:00:00',
            'schedule_snapshot' => ['start' => '2026-12-03T07:45:00+07:00', 'end' => '2026-12-03T16:00:00+07:00', 'grace_minutes' => 0],
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip, 'office_name' => 'Kantor uji'],
        ]);
        $request = $this->requestFor($admin, $employee, 'koreksi', '2026-12-03', '2026-12-03');
        $request->update(['details' => ['proposed_check_in' => '2026-12-03T07:40:00+07:00']]);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $this->actingAs($sdm)->get('/admin/requests')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.data.0.id', $request->id)->where('data.rows.data.0.can_decide', true));

        $this->post('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Pengajuan absensi diterapkan ke laporan kehadiran.');
        $this->assertSame('07:40', $session->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('16:00', $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->get('/admin/attendance?from=2026-12-03&to=2026-12-03')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.status', 'hadir'));
        $this->actingAs($admin)->postJson('/admin/requests/'.$request->id.'/decision', ['decision' => 'approved'])->assertConflict();

        $this->assertDatabaseCount('approval_actions', 1);
        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $request->id, 'user_id' => $sdm->id, 'decision' => 'approved']);
        $this->assertDatabaseCount('attendance_sessions', 1);
    }

    public function test_super_admin_can_decide_all_request_types_assigned_to_other_approvers(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin', 'all_offices' => false]);
        $sdm = User::factory()->create(['role' => 'admin_sdm']);
        $employee = Employee::factory()->create();
        foreach (['cuti', 'sakit', 'izin', 'koreksi', 'klaim', 'lembur'] as $type) {
            $item = $this->requestFor($sdm, $employee, $type, '2026-12-01', '2026-12-01');
            $this->assertTrue($admin->can('decide', $item));
        }
        $sick = $this->requestFor($sdm, $employee, 'sakit', '2026-12-02', '2026-12-02');
        $permit = $this->requestFor($sdm, $employee, 'izin', '2026-12-03', '2026-12-03');
        $this->actingAs($admin)->get('/admin/requests?request_type=sakit')->assertInertia(fn (Assert $page) => $page->where('data.rows.data.0.can_decide', true));
        $this->post('/admin/requests/'.$sick->id.'/decision', ['decision' => 'approved'])->assertRedirect();
        $this->post(route('requests.approve-all'), ['confirmed' => true, 'request_ids' => [$permit->id]])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('approved', $permit->fresh()->status);
        $this->assertDatabaseHas('approval_actions', ['employee_request_id' => $sick->id, 'user_id' => $admin->id]);
        $admin->active = false;
        $this->assertFalse($admin->can('decide', $permit));
    }

    public function test_admin_sdm_cannot_take_over_branch_approvals_or_requests_outside_office_scope(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $sdm = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $branchApprover = User::factory()->create(['role' => 'kepala_cabang']);
        $own = Employee::factory()->create();
        $outside = Employee::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $sdm->id, 'office_id' => $own->office_id]);
        $outsideRequest = $this->requestFor($admin, $outside, 'sakit', '2026-12-01', '2026-12-01');
        $branchRequest = $this->requestFor($branchApprover, $own, 'sakit', '2026-12-01', '2026-12-01');

        $this->actingAs($sdm)->get('/admin/requests')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.id', $branchRequest->id)->where('data.rows.data.0.can_decide', false));
        $this->postJson('/admin/requests/'.$outsideRequest->id.'/decision', ['decision' => 'approved'])->assertForbidden();
        $this->postJson('/admin/requests/'.$branchRequest->id.'/decision', ['decision' => 'approved'])->assertForbidden();
        $this->assertDatabaseCount('approval_actions', 0);
    }

    public function test_bulk_approval_candidates_follow_filters_across_pages(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['name' => 'Pegawai Pencarian Unik', 'nip' => '999-123']);
        DB::table('leave_types')->where('id', 1)->update(['default_days' => 20]);
        $ids = [];
        for ($day = 1; $day <= 16; $day++) {
            $date = sprintf('2026-12-%02d', $day);
            $ids[] = $this->requestFor($admin, $employee, 'cuti', $date, $date)->id;
        }
        $this->requestFor($admin, $employee, 'cuti', '2026-11-30', '2026-11-30');
        $this->requestFor($admin, $employee, 'koreksi', '2026-12-01', '2026-12-01');
        $this->requestFor($admin, Employee::factory()->create(), 'cuti', '2026-12-01', '2026-12-01');

        $url = '/admin/requests?status=submitted&request_type=cuti&from=2026-12-01&office_id='.$employee->office_id;
        $this->actingAs($admin)->get($url.'&page=2')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 16)->has('data.rows.data', 1)->where('data.bulkApprovalIds', $ids));
        foreach (['999-123', 'Pencarian Unik'] as $search) {
            $this->get('/admin/requests?request_type=cuti&from=2026-12-01&q='.urlencode($search))
                ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 16)->where('data.bulkApprovalIds', $ids));
        }
        $this->get('/admin/requests?status=approved')->assertInertia(fn (Assert $page) => $page->has('data.bulkApprovalIds', 0));
    }

    public function test_bulk_approval_applies_corrections_and_leave_once_and_reports_skipped_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 19:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $branchApprover = User::factory()->create(['role' => 'kepala_cabang']);
        $employee = Employee::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-03', 'status' => 'hadir',
            'check_in_at' => null, 'check_out_at' => '2026-12-03 09:00:00',
            'schedule_snapshot' => ['start' => '2026-12-03T07:45:00+07:00', 'end' => '2026-12-03T16:00:00+07:00', 'grace_minutes' => 0],
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip],
        ]);
        $correction = $this->requestFor($admin, $employee, 'koreksi', '2026-12-03', '2026-12-03');
        $correction->update(['details' => [
            'proposed_check_in' => '2026-12-03T07:40:00+07:00',
            'proposed_check_out' => '2026-12-03T16:15:00+07:00',
        ]]);
        $recorded = $this->requestFor($admin, $employee, 'koreksi', '2026-12-03', '2026-12-03');
        $recorded->update(['details' => ['proposed_check_out' => '2026-12-03T16:15:00+07:00']]);
        $leave = $this->requestFor($admin, $employee, 'cuti', '2026-12-04', '2026-12-04');
        $insufficient = $this->requestFor($admin, $employee, 'cuti', '2026-12-07', '2026-12-07');
        $insufficient->update(['duration' => 200]);
        $branch = $this->requestFor($branchApprover, $employee, 'cuti', '2026-12-08', '2026-12-08');
        $outside = $this->requestFor($admin, Employee::factory()->create(), 'cuti', '2026-12-09', '2026-12-09');
        $sick = $this->requestFor($admin, $employee, 'sakit', '2026-12-10', '2026-12-10');
        $eligible = [$correction->id, $recorded->id, $leave->id, $sick->id];
        $ids = [...$eligible, $insufficient->id, $branch->id, $outside->id];

        $this->actingAs($admin)->get('/admin/requests?status=submitted')->assertInertia(fn (Assert $page) => $page
            ->where('data.bulkApprovalIds', $eligible)->where('data.bulkApprovalBlockedCount', 2));
        $this->get('/admin/requests?approval_blocked=1&status=submitted')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 2)
            ->where('data.rows.data.0.id', $branch->id)
            ->where('data.rows.data.1.id', $insufficient->id)
            ->where('data.bulkApprovalIds', [])->where('data.bulkApprovalBlockedCount', 2));
        $this->get('/admin/requests?approval_blocked=1&request_type=koreksi')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 0));
        $this->get('/admin/requests?approval_blocked=1&request_type=sakit')->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 0)->where('data.bulkApprovalBlockedCount', 0));

        $this->from('/admin/requests')->post(route('requests.approve-all'), ['confirmed' => true, 'request_ids' => $ids])
            ->assertRedirect('/admin/requests')->assertSessionHas('success', '4 pengajuan berhasil disetujui.')
            ->assertSessionHas('warning', '2 pengajuan dilewati karena status atau aksesnya tidak sesuai. 1 pengajuan masih menunggu. Saldo cuti tidak mencukupi.');

        $this->assertSame('07:40', $session->fresh()->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('16:15', $session->fresh()->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        foreach ([$correction, $recorded, $leave, $sick] as $approved) {
            $this->assertDatabaseHas('employee_requests', ['id' => $approved->id, 'status' => 'approved']);
        }
        foreach ([$insufficient, $branch, $outside] as $pending) {
            $this->assertDatabaseHas('employee_requests', ['id' => $pending->id, 'status' => 'submitted']);
        }
        $this->post(route('requests.approve-all'), ['confirmed' => true, 'request_ids' => $ids])->assertSessionMissing('success');
        $this->assertDatabaseCount('approval_actions', 4);
        $this->assertDatabaseCount('leave_ledger', 1);
        $this->assertDatabaseHas('leave_ledger', ['employee_request_id' => $leave->id, 'change' => -1]);
    }
}
