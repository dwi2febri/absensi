<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\WorkCalendarService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ShiftDeletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function pattern(string $name): Shift
    {
        return Shift::create(['name' => $name, 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]);
    }

    public function test_active_pattern_cannot_be_deleted_and_inactive_pattern_can_be_deleted(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $active = $this->pattern('Jadwal aktif');
        $inactive = $this->pattern('Jadwal custom');
        app(WorkCalendarService::class)->activate($admin, $active);
        $this->actingAs($admin)->delete('/admin/shifts/'.$active->id)->assertSessionHasErrors('shift');
        $this->assertNotNull(Shift::find($active->id));
        $this->delete('/admin/shifts/'.$inactive->id)->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();
        $this->assertSoftDeleted($inactive);
        $this->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page->has('data.shifts', 1)->where('data.shifts.0.id', $active->id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.delete', 'subject' => (string) $inactive->id]);
    }

    public function test_deleting_inactive_pattern_preserves_manual_and_recurring_history(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $old = $this->pattern('Jadwal sebelumnya');
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 27)->startOfDay());
        app(WorkCalendarService::class)->activate($admin, $old);
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $old->id, 'work_date' => '2026-11-28']);
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 11, 30)->startOfDay());
        $new = $this->pattern('Jadwal terbaru');
        app(WorkCalendarService::class)->activate($admin, $new);
        $this->actingAs($admin)->delete('/admin/shifts/'.$old->id)->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();
        $range = collect(app(WorkCalendarService::class)->range($employee, '2026-11-27', '2026-11-30'))->keyBy('work_date');
        $this->assertSame('Jadwal sebelumnya', $range['2026-11-27']['name']);
        $this->assertSame('Jadwal sebelumnya', $range['2026-11-28']['name']);
        $this->assertSame('Jadwal terbaru', $range['2026-11-30']['name']);
        $this->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page->where('data.shiftNames.'.$old->id, 'Jadwal sebelumnya'));
        $this->post('/admin/schedules', ['employee_ids' => [$employee->id], 'shift_id' => $old->id, 'from' => '2026-12-01', 'to' => '2026-12-01', 'weekdays_only' => false])->assertNotFound();
    }

    public function test_monitor_and_scoped_admin_cannot_delete_global_patterns(): void
    {
        $shift = $this->pattern('Jadwal');
        $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($monitor)->delete('/admin/shifts/'.$shift->id)->assertForbidden();
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->delete('/admin/shifts/'.$shift->id)->assertForbidden();
        $this->assertNotNull(Shift::find($shift->id));
    }
}
