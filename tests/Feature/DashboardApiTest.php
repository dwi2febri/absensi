<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\SemarDataApi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_api_matches_composition_and_branch_scope(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-03 18:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $office = Office::factory()->create(['type' => 'KP']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $present = Employee::factory()->create(['office_id' => $office->id]);
        Employee::factory()->create(['office_id' => $office->id]);
        $outside = Employee::factory()->create();
        AttendanceSession::create([
            'employee_id' => $present->id, 'work_date' => '2026-02-03', 'check_in_at' => '2026-02-03 01:10:00',
            'status' => 'terlambat', 'late_minutes' => 10,
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $office->id],
        ]);
        $token = $admin->createToken('integration', [SemarDataApi::DASHBOARD_ABILITY])->plainTextToken;
        $url = '/api/v1/reports/dashboard?date=2026-02-03';
        $this->withToken($token)->getJson($url)->assertOk()
            ->assertJsonPath('data.attendance_composition.total', 2)
            ->assertJsonPath('data.attendance_composition.present_percentage', 50)
            ->assertJsonPath('data.attendance_composition.items.1.count', 1)
            ->assertJsonPath('data.attendance_composition.items.3.count', 1)
            ->assertJsonPath('data.leave_composition.total', 0)
            ->assertJsonPath('data.attendance_trend.6.late', 1)
            ->assertJsonCount(1, 'data.branches')->assertJsonPath('data.branches.0.present_percentage', 50)
            ->assertJsonPath('meta.period.from', '2026-01-28')->assertJsonMissingPath('data.activity')
            ->assertHeader('Cache-Control', 'no-store, private');
        foreach (['attendance-composition' => 'attendance_composition', 'leave-composition' => 'leave_composition', 'attendance-trend' => 'attendance_trend', 'branches' => 'branches'] as $section => $key) {
            $response = $this->getJson('/api/v1/reports/dashboard/'.$section.'?date=2026-02-03')->assertOk();
            $this->assertSame([$key], array_keys($response->json('data')));
        }
        $this->getJson($url.'&chart_period=yearly')->assertOk()->assertJsonCount(2, 'data.attendance_trend')
            ->assertJsonPath('meta.period.interval', 'month');
        $this->getJson($url.'&office_id='.$outside->office_id)->assertOk()->assertJsonPath('data.attendance_composition.total', 0)->assertJsonCount(0, 'data.branches');
        $this->getJson($url.'&chart_period=invalid')->assertUnprocessable();
        $this->getJson('/api/v1/me')->assertForbidden();
        $this->postJson('/api/v1/requests', [])->assertForbidden();
    }

    public function test_dashboard_api_requires_dashboard_ability_and_admin_role(): void
    {
        $url = '/api/v1/reports/dashboard?date=2026-02-03';
        $this->getJson($url)->assertUnauthorized();
        foreach ([
            ['super_admin', [SemarDataApi::ABILITY], true],
            ['super_admin', ['unrelated:read'], true],
            ['pegawai', [SemarDataApi::DASHBOARD_ABILITY], true],
            ['kepala_cabang', [SemarDataApi::DASHBOARD_ABILITY], true],
            ['admin_sdm', [SemarDataApi::DASHBOARD_ABILITY], false],
        ] as [$role, $abilities, $active]) {
            Auth::forgetGuards();
            $user = User::factory()->create(['role' => $role, 'active' => $active]);
            $token = $user->createToken('test', $abilities)->plainTextToken;
            $this->withToken($token)->getJson($url)->assertForbidden();
            $this->getJson('/api/v1/reports/dashboard/attendance-composition?date=2026-02-03')->assertForbidden();
        }
    }
}
