<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\ReadOnlySimpegSource;
use App\Services\SimpegService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SimpegDirectoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_mysql_sync_updates_profile_without_duplicate_or_account_changes(): void
    {
        $office = Office::factory()->create();
        $user = User::factory()->create(['role' => 'approver', 'password' => 'existing-password-123']);
        $originalHash = $user->password;
        $employee = Employee::factory()->create(['user_id' => $user->id, 'simpeg_id' => 'SIM001', 'nip' => 'SIM001', 'office_id' => $office->id]);
        config(['hadir.simpeg_driver' => 'mysql']);
        $rows = [['id' => 'SIM001', 'nip' => 'SIM001', 'nama' => 'Pegawai Dari SIMPEG', 'jenis_kelamin' => 'Laki-laki', 'jabatan' => 'Analis', 'work_unit' => 'Operasional', 'job_level' => 'Staf', 'job_group' => 'Layanan', 'kode_kantor_detail' => $office->code, 'aktif' => true]];
        $this->mock(ReadOnlySimpegSource::class)->shouldReceive('fetch')->twice()->andReturn($rows);

        app(SimpegService::class)->sync();
        app(SimpegService::class)->sync();

        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'name' => 'Pegawai Dari SIMPEG', 'gender' => 'male', 'work_unit' => 'Operasional', 'job_level' => 'Staf', 'job_group' => 'Layanan', 'position' => 'Analis', 'user_id' => $user->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'password' => $originalHash, 'role' => 'approver']);
        $this->assertDatabaseCount('employee_attendance_locations', 0);
    }

    public function test_unknown_office_rejects_entire_roster_before_writing(): void
    {
        $office = Office::factory()->create(['code' => '001000']);
        config(['hadir.simpeg_driver' => 'mysql']);
        $this->mock(ReadOnlySimpegSource::class)->shouldReceive('fetch')->once()->andReturn([
            ['id' => 'SIM001', 'nip' => 'SIM001', 'nama' => 'Pegawai A', 'kode_kantor_detail' => $office->code, 'aktif' => true],
            ['id' => 'SIM002', 'nip' => 'SIM002', 'nama' => 'Pegawai B', 'kode_kantor_detail' => '999999', 'aktif' => true],
        ]);

        try {
            app(SimpegService::class)->sync();
            $this->fail('Roster dengan kantor tidak dikenal harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.1.kode_kantor_detail', $exception->errors());
        }

        $this->assertDatabaseCount('employees', 0);
        $this->assertDatabaseCount('employee_assignments', 0);
    }

    public static function profileFilters(): array
    {
        return ['unit' => ['work_unit', 'Operasional', 'Kredit'], 'jabatan' => ['position', 'Analis', 'Kepala'], 'level' => ['job_level', 'Staf', 'Pimpinan'], 'grup' => ['job_group', 'Layanan', 'Manajemen']];
    }

    #[DataProvider('profileFilters')]
    public function test_each_simpeg_profile_filter_is_applied(string $column, string $wanted, string $other): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();
        $match = Employee::factory()->create(['office_id' => $office->id, $column => $wanted]);
        Employee::factory()->create(['office_id' => $office->id, $column => $other]);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees?'.http_build_query([$column => $wanted]))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin')->has('data.rows.data', 1)->where('data.rows.data.0.id', $match->id));
    }

    public function test_office_scope_limits_rows_filter_options_and_history(): void
    {
        $own = Office::factory()->create();
        $outside = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $own->id]);
        $employee = Employee::factory()->create(['office_id' => $own->id, 'work_unit' => 'Unit Dalam Cakupan']);
        Employee::factory()->create(['office_id' => $outside->id, 'work_unit' => 'Unit Rahasia']);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.id', $employee->id)->has('data.filterOptions.work_unit', 1)->where('data.filterOptions.work_unit.0.value', 'Unit Dalam Cakupan')->where('data.canSync', false));
        $this->get('/admin/employees?office_id='.$outside->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 0));
    }

    public function test_branch_and_office_filters_apply_to_employee_placement(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['code' => '001', 'name' => 'Cabang A']);
        $office = Office::factory()->create(['branch_id' => $branch->id]);
        $wanted = Employee::factory()->create(['office_id' => $office->id]);
        Employee::factory()->create();
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees?branch_id='.$branch->id.'&office_id='.$office->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.id', $wanted->id));
    }

    public function test_employee_search_matches_source_id_and_unit_name(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $wanted = Employee::factory()->create(['simpeg_id' => '0000123', 'work_unit' => 'Layanan Khusus']);
        Employee::factory()->create(['work_unit' => 'Unit Lain']);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees?q=0000123')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.id', $wanted->id));
        $this->get('/admin/employees?q=Layanan%20Khusus')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.id', $wanted->id));
    }

    public function test_inactive_employees_are_hidden_by_default_and_filterable(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->create();
        $inactive = Employee::factory()->create(['active' => false]);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/employees')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.active', true));
        $this->get('/admin/employees?employee_status=inactive')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 1)->where('data.rows.data.0.id', $inactive->id));
        $this->get('/admin/employees?employee_status=all')->assertOk()->assertInertia(fn (Assert $page) => $page->has('data.rows.data', 2));
    }

    public function test_invalid_page_size_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($admin)->getJson('/admin/employees?per_page=10000')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_scoped_admin_cannot_trigger_global_simpeg_sync(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm']);
        $this->mock(ReadOnlySimpegSource::class)->shouldNotReceive('fetch');

        $this->actingAs($admin)->post('/admin/simpeg/sync')->assertForbidden();
    }
}
