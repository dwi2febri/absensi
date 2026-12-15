<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceService;
use App\Services\ReportService;
use App\Services\RequestService;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WeeklyScheduleTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function activate(array $weekdays = [1, 2, 3, 4, 5]): Shift
    {
        $shift = Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 5, 'weekdays' => $weekdays]);
        app(WorkCalendarService::class)->activate(User::factory()->create(['role' => 'super_admin']), $shift);

        return $shift;
    }

    public function test_weekly_pattern_applies_to_existing_and_future_employees(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00', 'Asia/Jakarta'));
        $existing = Employee::factory()->create();
        $this->activate();
        $new = Employee::factory()->create();
        foreach ([$existing, $new] as $employee) {
            $this->assertCount(5, app(WorkCalendarService::class)->range($employee, '2026-11-30', '2026-12-06'));
        }
        $this->assertDatabaseCount('work_schedules', 0);
    }

    public function test_six_day_pattern_includes_saturday_but_excludes_holidays_and_sunday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30', 'Asia/Jakarta'));
        $this->activate([1, 2, 3, 4, 5, 6]);
        DB::table('holidays')->insert(['date' => '2026-12-01', 'name' => 'Libur']);
        $rows = app(WorkCalendarService::class)->range(Employee::factory()->create(), '2026-11-30', '2026-12-06');
        $this->assertCount(5, $rows);
        $this->assertContains('2026-12-05', array_column($rows, 'work_date'));
        $this->assertNotContains('2026-12-01', array_column($rows, 'work_date'));
    }

    public function test_custom_weekdays_and_manual_override_are_respected(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30', 'Asia/Jakarta'));
        $this->activate([1, 3]);
        $employee = Employee::factory()->create();
        $special = Shift::create(['name' => 'Khusus', 'start_time' => '10:00', 'end_time' => '18:00']);
        WorkSchedule::create(['employee_id' => $employee->id, 'shift_id' => $special->id, 'work_date' => '2026-12-01']);
        $rows = app(WorkCalendarService::class)->range($employee, '2026-11-30', '2026-12-06');
        $this->assertCount(3, $rows);
        $this->assertSame('Khusus', $rows[1]['name']);
    }

    public function test_admin_assigns_custom_workdays_and_hours_to_multiple_employees_in_scope(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $regular = $this->activate();
        $first = Employee::factory()->create(['position' => 'Sopir']);
        $second = Employee::factory()->create(['office_id' => $first->office_id, 'position' => 'Sopir']);
        $outside = Employee::factory()->create(['position' => 'Sopir']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $first->office_id]);
        DB::table('holidays')->insert(['date' => '2026-12-11', 'name' => 'Libur internal']);
        $payload = [
            'name' => 'Pickup setoran', 'employee_ids' => [$first->id, $second->id], 'from' => '2026-12-04', 'to' => '2026-12-11',
            'days' => [
                ['weekday' => 5, 'start_time' => '06:30', 'end_time' => '15:00', 'grace_minutes' => 0],
                ['weekday' => 7, 'start_time' => '08:00', 'end_time' => '12:00', 'grace_minutes' => 5],
            ],
        ];
        $endpoint = route('schedules.custom.store');
        $this->actingAs($admin)->from('/admin/schedules');
        $this->post($endpoint, [...$payload, 'employee_ids' => [$first->id, $outside->id]])->assertForbidden();
        $this->post($endpoint, [...$payload, 'days' => [['weekday' => 7, 'start_time' => '08:00', 'end_time' => '08:00', 'grace_minutes' => 0]]])
            ->assertSessionHasErrors('days.0.end_time');
        $this->assertDatabaseCount('work_schedules', 0);
        $this->post($endpoint, $payload)->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_custom_schedules', 2);
        $this->assertDatabaseCount('work_schedules', 0);

        $calendar = app(WorkCalendarService::class);
        foreach ([$first, $second] as $employee) {
            $rows = collect($calendar->range($employee, '2026-12-04', '2026-12-11'))->keyBy('work_date');
            $this->assertSame('06:30', $rows['2026-12-04']['start_time']);
            $this->assertSame('12:00', $rows['2026-12-06']['end_time']);
            $this->assertSame('Reguler', $rows['2026-12-07']['name']);
            $this->assertFalse($rows->has('2026-12-11'));
        }
        $this->assertSame('Reguler', $calendar->range($outside, '2026-12-04', '2026-12-04')[0]['name']);
        $this->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page
            ->has('data.shifts', 1)->where('data.shifts.0.id', $regular->id)->has('data.employees', 2));
    }

    public function test_custom_flexible_schedule_uses_the_full_day_without_manual_hours(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['position' => 'Staf']);
        $this->activate();
        $payload = [
            'name' => 'Fleksibel per pegawai', 'employee_ids' => [$employee->id],
            'from' => '2026-12-04', 'to' => '2026-12-04',
            'overnight_checkout' => true, 'days' => [['weekday' => 5]],
        ];
        $this->actingAs($admin)->from('/admin/schedules')->post(route('schedules.custom.store'), $payload)
            ->assertSessionHasErrors(['days.0.start_time', 'days.0.end_time']);
        $this->post(route('schedules.custom.store'), [...$payload, 'flexible' => true])->assertSessionHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 23:55', 'Asia/Jakarta'));
        $schedule = app(AttendanceService::class)->schedule($employee, 'check-in');
        $this->assertTrue($schedule['flexible']);
        $this->assertTrue($schedule['overnight_checkout']);
        $this->assertSame('2026-12-03T17:00:00+00:00', $schedule['start']);
        $this->assertSame('2026-12-04T16:59:59+00:00', $schedule['end']);
        $this->assertSame([0, 0], AttendanceService::timingMinutes($schedule, now(), null));

        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00', 'Asia/Jakarta'));
        $row = app(ReportService::class)->attendanceRecap($admin, ['from' => '2026-12-04', 'to' => '2026-12-04', 'employee_id' => $employee->id])->sole();
        $this->assertSame(1, $row['work_days']);
        $this->assertSame(0, $row['absent']);
    }

    public function test_open_ended_schedule_stops_for_one_employee_without_erasing_past_occurrences(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Jakarta'));
        $this->activate();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $first = Employee::factory()->create();
        $second = Employee::factory()->create(['office_id' => $first->office_id]);
        $payload = ['name' => 'Pickup setoran', 'employee_ids' => [$first->id, $second->id], 'from' => '2026-12-04',
            'days' => [['weekday' => 5, 'start_time' => '06:30', 'end_time' => '15:00', 'grace_minutes' => 0],
                ['weekday' => 7, 'start_time' => '08:00', 'end_time' => '12:00', 'grace_minutes' => 0]]];
        $this->actingAs($admin)->from('/admin/schedules')->post(route('schedules.custom.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('schedules.custom.store'), $payload)->assertSessionHasErrors('employee_ids');
        $assignment = DB::table('employee_custom_schedules')->where('employee_id', $first->id)->first();
        $this->assertNull($assignment->ends_on);
        $calendar = app(WorkCalendarService::class);
        $this->assertSame('Pickup setoran', $calendar->range($first, '2028-01-07', '2028-01-07')[0]['name']);

        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:00', 'Asia/Jakarta'));
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->delete(route('schedules.custom.stop', $assignment->id))->assertNotFound();
        $this->actingAs($admin)->delete(route('schedules.custom.stop', $assignment->id))->assertRedirect('/admin/schedules');
        $this->assertDatabaseHas('employee_custom_schedules', ['id' => $assignment->id, 'stopped_on' => '2026-12-11']);
        $this->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page
            ->where('data.customSchedules.total', 1)->has('data.customSchedules.data', 1)
            ->where('data.customSchedules.data.0.employee_id', $second->id));
        $this->assertSame('Pickup setoran', $calendar->range($first, '2026-12-06', '2026-12-06')[0]['name']);
        $this->assertSame('Reguler', $calendar->range($first, '2026-12-11', '2026-12-11')[0]['name']);
        $this->assertSame('Pickup setoran', $calendar->range($second, '2026-12-11', '2026-12-11')[0]['name']);
        $rows = app(ReportService::class)->attendanceRows($admin, ['from' => '2026-12-06', 'to' => '2026-12-06', 'status' => 'alpha']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $rows->pluck('employee_id')->all());
    }

    public function test_special_schedule_by_position_assigns_active_employees_in_scope_and_skips_holidays_and_weekends(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $shift = $this->activate();
        $guard = Employee::factory()->create(['position' => 'Satpam']);
        $driver = Employee::factory()->create(['position' => 'Sopir', 'office_id' => $guard->office_id]);
        $clerk = Employee::factory()->create(['position' => 'Staf', 'office_id' => $guard->office_id]);
        Employee::factory()->create(['position' => 'Satpam', 'office_id' => $guard->office_id, 'active' => false]);
        $outside = Employee::factory()->create(['position' => 'Satpam']);
        Employee::factory()->create(['position' => 'Kepala Cabang', 'office_id' => $outside->office_id]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $guard->office_id]);
        DB::table('holidays')->insert(['date' => '2026-12-07', 'name' => 'Libur internal']);

        $this->actingAs($admin)->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page->where('data.assignmentPositions', [
            ['label' => 'Satpam', 'value' => 'satpam'], ['label' => 'Sopir', 'value' => 'sopir'], ['label' => 'Staf', 'value' => 'staf'],
        ]));
        $payload = ['assignment_target' => 'positions', 'positions' => ['satpam', 'sopir'], 'employee_ids' => [$clerk->id],
            'shift_id' => $shift->id, 'from' => '2026-12-04', 'to' => '2026-12-07', 'weekdays_only' => true];
        $this->from('/admin/schedules')->post('/admin/schedules', [...$payload, 'positions' => ['satpam', 'kepala cabang']])
            ->assertSessionHasErrors(['positions']);
        $this->assertDatabaseCount('work_schedules', 0);

        $this->post('/admin/schedules', $payload)->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();
        $this->post('/admin/schedules', $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('work_schedules', 2);
        foreach ([$guard, $driver] as $employee) {
            $this->assertDatabaseHas('work_schedules', ['employee_id' => $employee->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-04']);
        }
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'schedule.assign']);
        $this->post('/admin/schedules', ['employee_ids' => [$outside->id], 'shift_id' => $shift->id,
            'from' => '2026-12-05', 'to' => '2026-12-05', 'weekdays_only' => false])->assertForbidden();
        $this->post('/admin/schedules', ['employee_ids' => [$clerk->id], 'shift_id' => $shift->id,
            'from' => '2026-12-05', 'to' => '2026-12-05', 'weekdays_only' => false])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('work_schedules', ['employee_id' => $clerk->id, 'shift_id' => $shift->id, 'work_date' => '2026-12-05']);
    }

    public function test_activation_keeps_previous_period_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23', 'Asia/Jakarta'));
        $first = $this->activate();
        $this->travelTo(CarbonImmutable::parse('2026-11-30', 'Asia/Jakarta'));
        $this->activate([1, 2, 3, 4, 5, 6]);
        $first->update(['name' => 'Edited', 'start_time' => '09:00']);
        $rows = app(WorkCalendarService::class)->range(Employee::factory()->create(), '2026-11-23', '2026-12-06');
        $this->assertCount(11, $rows);
        $this->assertSame('Reguler', $rows[0]['name']);
        $this->assertSame('07:45', substr($rows[0]['start_time'], 0, 5));
    }

    public function test_flexible_workdays_are_independent_per_position_and_keep_legacy_rules(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Jakarta'));
        $this->activate(range(1, 7));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $guard = Employee::factory()->create(['position' => 'Satpam']);
        $driver = Employee::factory()->create(['position' => 'Sopir']);
        $clerk = Employee::factory()->create(['position' => 'Staf']);
        DB::table('flexible_attendance_rules')->insert(['effective_from' => '2026-12-03', 'positions' => '["satpam"]']);
        DB::table('holidays')->insert(['date' => '2026-12-06', 'name' => 'Libur internal']);
        $calendar = app(WorkCalendarService::class);

        $this->actingAs($admin)->get('/admin/schedules')->assertInertia(fn (Assert $page) => $page
            ->where('data.flexiblePositions.rules', [['position' => 'satpam', 'weekdays' => [1, 2, 3, 4, 5, 6, 7], 'overnight_checkout' => true]]));
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Asia/Jakarta'));
        $endpoint = route('schedules.flexible-positions.update');
        $this->from('/admin/schedules')->put($endpoint, ['rules' => [['position' => 'satpam', 'weekdays' => []]]])
            ->assertSessionHasErrors('rules.0.weekdays');
        $this->put($endpoint, ['rules' => [['position' => 'satpam', 'weekdays' => [6, 7], 'overnight_checkout' => false], ['position' => 'sopir', 'weekdays' => [5, 6]]]])
            ->assertRedirect('/admin/schedules')->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-03', '2026-12-05', '2026-12-06'], array_column($calendar->range($guard, '2026-12-03', '2026-12-06'), 'work_date'));
        $this->assertSame(['2026-12-04', '2026-12-05'], array_column($calendar->range($driver, '2026-12-04', '2026-12-06'), 'work_date'));
        $this->assertSame(['2026-12-04', '2026-12-05'], array_column($calendar->range($clerk, '2026-12-04', '2026-12-06'), 'work_date'));
        $this->assertSame([true, false, false], array_column($calendar->range($guard, '2026-12-03', '2026-12-06'), 'overnight_checkout'));
        $this->travelTo(CarbonImmutable::parse('2026-12-06 21:00', 'Asia/Jakarta'));
        $this->assertSame('2026-12-06', app(AttendanceService::class)->schedule($guard, 'check-in')['work_date']);
    }

    public function test_activation_endpoint_and_weekday_validation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $payload = ['name' => 'Senin Sabtu', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5, 6], 'activate_all' => true];
        $this->actingAs($admin)->post('/admin/shifts', $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('weekly_schedule_activations', 1);
        $this->post('/admin/shifts', [...$payload, 'weekdays' => []])->assertSessionHasErrors('weekdays');
        $this->post('/admin/shifts', [...$payload, 'weekdays' => [8]])->assertSessionHasErrors('weekdays.0');
        $this->post('/admin/shifts', [...$payload, 'weekdays' => [1, 1]])->assertSessionHasErrors('weekdays.0');
        $this->assertDatabaseCount('shifts', 1);
    }

    public function test_scoped_admin_cannot_activate_a_company_wide_pattern(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($admin)->post('/admin/shifts', ['name' => 'Test', 'start_time' => '08:00', 'end_time' => '16:00', 'grace_minutes' => 0, 'activate_all' => true])->assertForbidden();
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_attendance_uses_recurring_schedule_without_daily_assignments(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00', 'Asia/Jakarta'));
        $this->activate();
        $snapshot = app(AttendanceService::class)->schedule(Employee::factory()->create(), 'check-in');
        $this->assertSame('2026-11-30', $snapshot['work_date']);
        $this->assertSame(5, $snapshot['grace_minutes']);
    }

    public function test_mobile_api_and_leave_count_use_the_same_weekly_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00', 'Asia/Jakarta'));
        $this->activate([1, 2, 3, 4, 5, 6]);
        $employee = Employee::factory()->create();
        DB::table('holidays')->insert(['date' => '2026-12-01', 'name' => 'Libur']);
        Sanctum::actingAs(User::findOrFail($employee->user_id), ['mobile']);
        $this->getJson('/api/v1/me/schedule?from=2026-11-30&to=2026-12-06')->assertOk()->assertJsonCount(5, 'data');
        $request = app(RequestService::class)->submit($employee, ['type' => 'cuti', 'start_date' => '2026-11-30', 'end_date' => '2026-12-06', 'reason' => 'Keluarga']);
        $this->assertEquals(5, $request->duration);
        $this->getJson('/api/v1/me/schedule?from=2026-01-01&to=2028-01-01')->assertUnprocessable();
    }

    public function test_daily_times_are_used_by_mobile_and_attendance_without_changing_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'super_admin']);
        $daily = [];
        foreach (range(1, 6) as $day) {
            $daily[$day] = ['start_time' => '07:45', 'end_time' => $day === 6 ? '12:00' : '17:00', 'grace_minutes' => 0];
        }
        $payload = ['name' => 'BKK harian', 'start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0, 'weekdays' => range(1, 6), 'daily_times' => $daily, 'activate_all' => true];
        $this->actingAs($admin)->post('/admin/shifts', $payload)->assertSessionHasNoErrors();
        $shift = Shift::firstOrFail();
        $employee = Employee::factory()->create();
        Sanctum::actingAs(User::findOrFail($employee->user_id), ['mobile']);
        $this->getJson('/api/v1/me/schedule?from=2026-12-04&to=2026-12-06')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.end_time', '17:00')->assertJsonPath('data.1.end_time', '12:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-05 11:00', 'Asia/Jakarta'));
        $snapshot = app(AttendanceService::class)->schedule($employee, 'check-out');
        $this->assertSame('2026-12-05T05:00:00+00:00', $snapshot['end']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00', 'Asia/Jakarta'));
        $daily[6]['end_time'] = '13:00';
        $this->actingAs($admin)->put('/admin/shifts/'.$shift->id, [...$payload, 'daily_times' => $daily])->assertSessionHasNoErrors();
        $old = app(WorkCalendarService::class)->range($employee, '2026-12-05', '2026-12-05');
        $this->assertSame('12:00', $old[0]['end_time']);
        $new = app(WorkCalendarService::class)->range($employee, '2026-12-12', '2026-12-12');
        $this->assertSame('13:00', $new[0]['end_time']);
    }

    public function test_daily_times_require_valid_hours_for_every_selected_day(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $payload = ['name' => 'Harian', 'start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0, 'weekdays' => [1, 6], 'daily_times' => [1 => ['start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0]]];
        $this->actingAs($admin)->post('/admin/shifts', $payload)->assertSessionHasErrors('daily_times');
        $payload['weekdays'] = [1];
        $payload['daily_times'][1]['end_time'] = '07:45';
        $this->post('/admin/shifts', $payload)->assertSessionHasErrors('daily_times.1.end_time');
        $payload['daily_times'][1]['end_time'] = '25:00';
        $this->post('/admin/shifts', $payload)->assertSessionHasErrors('daily_times.1.end_time');
    }

    public function test_editing_saturday_is_persisted_and_returned_when_settings_are_reopened(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $shift = Shift::create(['name' => 'Jam Kerja', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [6]]);
        $daily = array_fill(1, 7, ['start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0]);
        $daily[6]['end_time'] = '12:00';
        $this->actingAs($admin)->putJson('/admin/shifts/'.$shift->id, [
            'name' => $shift->name, 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [6], 'activate_all' => true,
            'daily_times' => $daily,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('12:00', $shift->fresh()->daily_times[6]['end_time']);
        $this->get('/admin/schedules')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.shifts.0.daily_times.6.end_time', '12:00')
            ->where('data.activePattern.shift_snapshot', fn ($snapshot) => json_decode($snapshot, true)['daily_times'][6]['end_time'] === '12:00'));
    }

    public function test_missing_daily_times_migration_shows_actionable_error(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Schema::shouldReceive('hasColumn')->once()->with('shifts', 'daily_times')->andReturn(false);
        $this->actingAs($admin)->post('/admin/shifts', [
            'name' => 'Jam Kerja', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [6],
            'daily_times' => [6 => ['start_time' => '07:45', 'end_time' => '12:00', 'grace_minutes' => 0]],
        ])->assertSessionHasErrors(['daily_times' => 'Jam harian belum dapat disimpan. Jalankan php artisan migrate --force pada server, lalu simpan kembali.']);
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_edit_without_daily_times_cannot_silently_save_fallback_hours(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $shift = Shift::create(['name' => 'Jam Kerja', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [6]]);

        $this->actingAs($admin)->put('/admin/shifts/'.$shift->id, [
            'name' => 'Perubahan tidak lengkap', 'start_time' => '07:45', 'end_time' => '16:00',
            'grace_minutes' => 0, 'weekdays' => [6], 'activate_all' => true,
        ])->assertSessionHasErrors('daily_times');

        $this->assertSame('Jam Kerja', $shift->fresh()->name);
        $this->assertDatabaseCount('weekly_schedule_activations', 0);
    }
}
