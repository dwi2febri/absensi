<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAttendanceEditTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attendance(): AttendanceSession
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 19:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();

        return AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-03', 'status' => 'hadir',
            'check_in_at' => '2026-12-03 00:45:00', 'check_out_at' => '2026-12-03 09:00:00',
            'schedule_snapshot' => ['start' => '2026-12-03T07:45:00+07:00', 'end' => '2026-12-03T16:00:00+07:00', 'grace_minutes' => 0],
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip],
        ]);
    }

    private function changes(): array
    {
        return [
            'check_in_date' => '2026-12-03', 'check_in_time' => '08:15',
            'check_out_date' => '2026-12-03', 'check_out_time' => '15:30',
            'reason' => 'Perbaikan jam berdasarkan bukti kehadiran.',
        ];
    }

    public function test_admin_edits_wib_times_recalculates_status_and_records_audit(): void
    {
        $session = $this->attendance();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->from('/admin/attendance')->put('/admin/attendance/'.$session->id.'/times', $this->changes())
            ->assertRedirect('/admin/attendance')->assertSessionHasNoErrors();

        $session->refresh();
        $this->assertSame('08:15', $session->check_in_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame('15:30', $session->check_out_at->setTimezone('Asia/Jakarta')->format('H:i'));
        $this->assertSame(30, $session->late_minutes);
        $this->assertSame(30, $session->early_minutes);
        $this->assertSame('terlambat', $session->status);
        $audit = DB::table('audit_logs')->where('action', 'attendance.correct')->sole();
        $changes = json_decode($audit->changes, true);
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame($this->changes()['reason'], $changes['reason']);
        $this->assertSame('admin', $changes['source']);
        $this->assertSame('hadir', $changes['before']['status']);
        $this->assertSame('terlambat', $changes['after']['status']);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', 'admin')
            ->assertJsonPath('data.clocks.check-out.source', 'admin');
    }

    public function test_admin_can_keep_a_single_clock_time(): void
    {
        $session = $this->attendance();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->put('/admin/attendance/'.$session->id.'/times', [...$this->changes(), 'check_in_time' => null])
            ->assertSessionHasNoErrors();

        $this->assertNull($session->fresh()->check_in_at);
        $this->assertSame(0, $session->fresh()->late_minutes);
        $this->assertNotNull($session->fresh()->check_out_at);
    }

    public function test_monitor_employee_and_out_of_scope_admin_cannot_edit(): void
    {
        $session = $this->attendance();
        $url = '/admin/attendance/'.$session->id.'/times';
        $this->put($url, $this->changes())->assertRedirect('/login');
        foreach (['admin', 'pegawai'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->put($url, $this->changes())->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))
            ->put($url, $this->changes())->assertNotFound();

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame('hadir', $session->fresh()->status);
    }

    public function test_invalid_edits_do_not_change_attendance(): void
    {
        $session = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        foreach ([
            ['reason' => '', 'error' => 'reason'],
            ['check_in_time' => null, 'check_out_time' => null, 'error' => 'check_in_time'],
            ['check_out_time' => '07:00', 'error' => 'check_out_time'],
            ['check_out_time' => '19:30', 'error' => 'operation'],
            ['check_in_date' => '2026-12-02', 'error' => 'check_in_time'],
        ] as $invalid) {
            $error = $invalid['error'];
            unset($invalid['error']);
            $this->put('/admin/attendance/'.$session->id.'/times', [...$this->changes(), ...$invalid])
                ->assertSessionHasErrors($error);
        }

        $this->assertSame('hadir', $session->fresh()->status);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
