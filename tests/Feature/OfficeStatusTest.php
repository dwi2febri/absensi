<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\EmployeeLocationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OfficeStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_inactive_head_offices_and_branches_are_excluded_from_filter_choices(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $active = DB::table('branches')->insertGetId(['code' => '901', 'name' => 'Cabang Aktif']);
        $inactive = DB::table('branches')->insertGetId(['code' => '902', 'name' => 'Cabang Nonaktif']);
        Office::factory()->create(['branch_id' => $active, 'type' => 'KC']);
        $disabled = Office::factory()->create(['branch_id' => $inactive, 'type' => 'KC', 'active' => false]);
        Office::factory()->create(['branch_id' => $inactive, 'type' => 'KK', 'active' => true]);
        $head = Office::factory()->create(['type' => 'KP', 'active' => true]);
        $region = Office::factory()->create(['type' => 'KW', 'active' => false]);

        foreach (['attendance', 'employees'] as $page) {
            $this->actingAs($admin)->get('/admin/'.$page)->assertOk()->assertInertia(fn (Assert $response) => $response
                ->where('branches', fn ($branches) => collect($branches)->pluck('id')->sort()->values()->all() === collect([-$head->id, $active])->sort()->values()->all()));
        }
        $this->get('/admin/offices')->assertOk()->assertInertia(fn (Assert $response) => $response
            ->where('offices', fn ($offices) => collect($offices)->contains('id', $disabled->id) && collect($offices)->contains('id', $region->id)));
    }

    public function test_office_can_be_disabled_and_restored_without_erasing_location_settings(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $office = Office::findOrFail($employee->office_id);
        $location = AttendanceLocation::factory()->create(['office_id' => $office->id, 'active' => true, 'requires_review' => false]);
        $service = app(EmployeeLocationService::class);
        $this->assertCount(1, $service->forEmployee($employee)['locations']);
        $url = '/admin/offices/'.$office->id.'/active';
        $this->actingAs($admin)->patch($url, ['active' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($url, ['active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($office->fresh()->active);
        $this->assertTrue($location->fresh()->active);
        $profile = $service->forEmployee($employee);
        $this->assertSame('inactive', $profile['default_office']['status']);
        $this->assertSame([], $profile['locations']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'office.status_update', 'subject' => (string) $office->id]);
        $this->patch($url, ['active' => true])->assertSessionHasNoErrors();
        $this->assertTrue($office->fresh()->active);
        $this->assertCount(1, $service->forEmployee($employee)['locations']);
        $this->assertNotSoftDeleted($office);
    }

    public function test_only_managing_admins_with_office_access_can_change_status(): void
    {
        $office = Office::factory()->create();
        $url = '/admin/offices/'.$office->id.'/active';
        $viewer = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
        $this->actingAs($viewer)->patch($url, ['active' => false])->assertForbidden();
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->patch($url, ['active' => false])->assertForbidden();
        $this->assertTrue($office->fresh()->active);
        DB::table('user_offices')->insert(['user_id' => $scoped->id, 'office_id' => $office->id]);
        $this->patch($url, ['active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($office->fresh()->active);
    }

    public function test_status_is_required_and_other_office_fields_cannot_be_changed(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        $url = '/admin/offices/'.$office->id.'/active';
        $this->actingAs($admin)->patch($url, [])->assertSessionHasErrors('active');
        $this->patch($url, ['active' => 'invalid'])->assertSessionHasErrors('active');
        $this->patch($url, ['active' => false, 'name' => 'Changed'])->assertSessionHasNoErrors();
        $this->assertSame($office->name, $office->fresh()->name);
    }
}
