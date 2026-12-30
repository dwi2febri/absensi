<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\EmployeeLocationService;
use App\Services\ReadOnlySimpegSource;
use App\Services\SimpegService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class AutomaticSimpegSyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sync_is_scheduled_every_minute_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'simpeg:sync'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    public function test_live_api_refreshes_directory_without_a_scheduled_sync(): void
    {
        $this->withoutVite();
        $this->freezeTime();
        $url = 'https://simpeg.test/api/simpeg/list-pegawai-aktif';
        config(['hadir.simpeg_api' => ['url' => $url, 'app' => 'test', 'token' => 'test']]);
        $employee = Employee::factory()->create();
        $office = Office::findOrFail($employee->office_id);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $monitor->id, 'office_id' => $office->id]);
        $row = ['employee_id' => $employee->nip, 'kode_kantor_detail' => $office->code, 'full_name' => 'Profil dari API', 'jenis_kelamin' => 'Perempuan'];
        Http::fake([$url => Http::sequence()
            ->push(['status' => 200, 'data' => [$row]])
            ->pushStatus(503)
            ->push(['status' => 200, 'data' => [[...$row, 'full_name' => 'Profil terbaru']]])]);

        $this->actingAs($admin)->from('/admin/settings')
            ->put(route('settings.simpeg-source.update'), ['driver' => SimpegService::LIVE_DRIVER])
            ->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $this->artisan('simpeg:sync', ['--scheduled' => true])->assertSuccessful();
        $this->get('/admin/settings')->assertOk();
        $this->actingAs($monitor)->get('/admin/employees', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/admin/employees')) ?? '',
            'X-Inertia-Partial-Component' => 'Admin',
            'X-Inertia-Partial-Data' => 'requestNotifications',
        ])->assertOk();
        Http::assertNothingSent();

        $this->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.simpegSource', SimpegService::LIVE_DRIVER)
            ->where('data.rows.data.0.name', 'Profil dari API'));
        $this->actingAs($admin)->get('/admin/employees')->assertOk();
        Http::assertSentCount(1);

        $this->travel(SimpegService::LIVE_INTERVAL_SECONDS)->seconds();
        $this->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.simpegSync.state', 'failed')
            ->where('data.rows.data.0.name', 'Profil dari API'));
        $this->get('/admin/employees')->assertOk();
        Http::assertSentCount(2);

        $this->travel(60)->seconds();
        $this->get('/admin/employees')->assertInertia(fn (Assert $page) => $page
            ->where('data.simpegSync.state', 'success')
            ->where('data.rows.data.0.name', 'Profil terbaru'));
        Http::assertSentCount(3);
        $this->assertSame('female', $employee->fresh()->gender);
    }

    public function test_failed_sync_retains_last_success_and_employee_profile(): void
    {
        $office = Office::factory()->create();
        $user = User::factory()->create(['password' => 'custom-password-123']);
        $employee = Employee::factory()->create([
            'user_id' => $user->id, 'office_id' => $office->id, 'position' => 'Jabatan Lama',
            'work_unit' => 'Unit Lama', 'job_level' => 'Level Lama', 'job_group' => 'Grup Lama',
            'email' => 'old@example.test', 'phone' => '08111111111', 'birthday_month_day' => 101,
        ]);
        $originalHash = $user->password;
        config(['hadir.simpeg_driver' => 'mysql']);
        $source = $this->mock(ReadOnlySimpegSource::class);
        $source->shouldReceive('fetch')->once()->andReturn([
            [
                'id' => $employee->simpeg_id, 'nip' => $employee->nip, 'nama' => 'Nama Terbaru',
                'kode_kantor_detail' => $office->code, 'aktif' => true, 'jabatan' => 'Analis',
                'work_unit' => 'Operasional', 'job_level' => 'Staf', 'job_group' => 'Layanan',
                'email' => ' latest@example.test ', 'phone' => '+62 812-3456-7890', 'birth_date' => '1996-05-21',
            ],
        ]);
        $service = app(SimpegService::class);
        $this->assertSame(1, $service->sync());
        $successfulStatus = $service->status();
        $this->assertSame('success', $successfulStatus['state']);
        $this->assertSame(1, $successfulStatus['count']);
        $this->assertNotNull($successfulStatus['last_success_at']);

        $source->shouldReceive('fetch')->once()->andThrow(new RuntimeException('private connection details'));
        $this->artisan('simpeg:sync')->expectsOutput('Sinkronisasi gagal. Periksa koneksi SIMPEG dan kesesuaian kode kantor.')->assertExitCode(1);

        $status = $service->status();
        $this->assertSame('failed', $status['state']);
        $this->assertSame($successfulStatus['last_success_at'], $status['last_success_at']);
        $this->assertStringNotContainsString('private connection details', json_encode($status));
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id, 'name' => 'Nama Terbaru', 'position' => 'Analis',
            'work_unit' => 'Operasional', 'job_level' => 'Staf', 'job_group' => 'Layanan',
            'email' => 'latest@example.test', 'phone' => '+6281234567890', 'birthday_month_day' => 521,
        ]);
        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_mysql_sync_deactivates_missing_employees_and_restores_them_when_they_return(): void
    {
        config(['hadir.simpeg_driver' => 'mysql']);
        $office = Office::factory()->create();
        $active = Employee::factory()->create(['office_id' => $office->id]);
        $account = User::factory()->create(['role' => 'pegawai', 'active' => true]);
        $missing = Employee::factory()->create(['user_id' => $account->id, 'office_id' => $office->id, 'synced_at' => now()->subDay()]);
        $local = Employee::factory()->create(['office_id' => $office->id, 'synced_at' => null]);
        $token = $account->createToken('mobile')->accessToken;
        $row = fn (Employee $employee): array => [
            'id' => $employee->simpeg_id, 'nip' => $employee->nip, 'nama' => $employee->name,
            'kode_kantor_detail' => $office->code, 'aktif' => true,
        ];
        $this->mock(ReadOnlySimpegSource::class)->shouldReceive('fetch')->twice()
            ->andReturn([$row($active)], [$row($active), $row($missing)]);

        $service = app(SimpegService::class);
        $service->sync();

        $this->assertDatabaseHas('employees', ['id' => $missing->id, 'active' => false, 'user_id' => $account->id]);
        $this->assertDatabaseHas('employees', ['id' => $local->id, 'active' => true]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);

        $service->sync();

        $this->assertDatabaseHas('employees', ['id' => $missing->id, 'active' => true, 'user_id' => $account->id]);
        $this->assertTrue($account->fresh()->active);
    }

    public function test_concurrent_sync_is_rejected_before_fetching_roster(): void
    {
        config(['cache.default' => 'array']);
        $lock = Cache::lock('hadir:simpeg-sync', 1800);
        $this->assertTrue($lock->get());
        $this->mock(ReadOnlySimpegSource::class)->shouldNotReceive('fetch');

        try {
            $this->artisan('simpeg:sync')->assertExitCode(1);
            $this->assertSame('waiting', app(SimpegService::class)->status()['state']);
        } finally {
            $lock->release();
        }
    }

    public function test_selected_api_source_updates_by_nip_and_preserves_local_attendance_data(): void
    {
        $url = 'https://simpeg.test/api/simpeg/list-pegawai-aktif';
        config(['hadir.simpeg_driver' => 'mysql', 'hadir.simpeg_api' => ['url' => $url, 'app' => 'semar-test', 'token' => 'test-token']]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['simpeg_id' => 'internal-001', 'nip' => '102-157']);
        $account = User::factory()->create(['role' => 'pegawai']);
        $missing = Employee::factory()->create(['user_id' => $account->id, 'synced_at' => now()]);
        $token = $account->createToken('mobile')->accessToken;
        $local = Employee::factory()->create(['synced_at' => null]);
        $point = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $assignment = ['employee_id' => $employee->id, 'attendance_location_id' => $point->id, 'valid_from' => '2026-12-01', 'assigned_by' => $admin->id, 'assignment_reason' => 'Penugasan'];
        DB::table('employee_attendance_locations')->insert($assignment);
        $photo = ['employee_id' => $employee->id, 'encrypted_path' => 'face/demo.bin', 'device_id' => 'android-test', 'platform' => 'android', 'consent_accepted_at' => now()];
        DB::table('face_registration_photos')->insert($photo);
        $disk = Storage::fake('local');
        $disk->put($photo['encrypted_path'], 'photo');
        $device = ['employee_id' => $employee->id, 'device_id' => 'android-test', 'name' => 'Android', 'platform' => 'android', 'active' => true];
        DB::table('employee_devices')->insert($device);
        Http::preventStrayRequests();
        $activeRow = [
            'employee_id' => $employee->nip, 'full_name' => 'Profil Terbaru', 'kode_kantor_detail' => '999999',
            'email' => ' user@example.test ', 'telp' => '+62 812-3456-7890',
            'job_position' => 'Analis', 'unit_kerja' => 'Operasional', 'level' => 'Staf', 'group_jabatan' => 'Layanan',
            'tanggal_lahir' => '17/12/1989',
        ];
        Http::fake([$url => Http::sequence()
            ->push(['status' => 200, 'data' => [$activeRow]])
            ->push(['status' => 200, 'data' => [$activeRow, [
                'employee_id' => $missing->nip, 'full_name' => $missing->name, 'kode_kantor_detail' => '999999',
            ]]])]);

        $endpoint = route('settings.simpeg-source.update');
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->put($endpoint, ['driver' => 'api'])->assertForbidden();
        $this->actingAs($admin)->from('/admin/settings')->put($endpoint, ['driver' => 'api'])->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $this->mock(ReadOnlySimpegSource::class)->shouldNotReceive('fetch');
        $this->artisan('simpeg:sync')->assertSuccessful();

        Http::assertSent(fn ($request) => $request->url() === $url && $request->hasHeader('App', 'semar-test') && $request->hasHeader('X-App-Token', 'test-token'));
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'simpeg_id' => 'internal-001', 'user_id' => $employee->user_id, 'office_id' => $employee->office_id, 'name' => 'Profil Terbaru', 'position' => 'Analis']);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'email' => 'user@example.test', 'phone' => '+6281234567890', 'birthday_month_day' => 1217]);
        $this->assertDatabaseHas('employees', ['id' => $missing->id, 'active' => false, 'user_id' => $account->id]);
        $this->assertDatabaseHas('employees', ['id' => $local->id, 'active' => true]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseCount('employees', 3);
        $this->assertDatabaseCount('employee_assignments', 0);
        $this->assertDatabaseHas('employee_attendance_locations', $assignment);
        $this->assertDatabaseHas('face_registration_photos', ['employee_id' => $employee->id, 'encrypted_path' => $photo['encrypted_path']]);
        $this->assertDatabaseHas('employee_devices', $device);
        $disk->assertExists($photo['encrypted_path']);

        $this->artisan('simpeg:sync')->assertSuccessful();
        $this->assertDatabaseHas('employees', ['id' => $missing->id, 'active' => true, 'user_id' => $account->id]);
    }

    public function test_api_sync_distinguishes_omitted_profile_values_from_explicit_removals(): void
    {
        $url = 'https://simpeg.test/api/simpeg/list-pegawai-aktif';
        config(['hadir.simpeg_driver' => 'api', 'hadir.simpeg_api' => ['url' => $url, 'app' => 'test', 'token' => 'test']]);
        $office = Office::factory()->create();
        $previous = [
            'email' => 'previous@example.test', 'phone' => '081234567890', 'birthday_month_day' => 102,
            'position' => 'Analis', 'work_unit' => 'Operasional', 'job_level' => 'Staf', 'job_group' => 'Layanan',
        ];
        $employee = Employee::factory()->create([...$previous, 'office_id' => $office->id]);
        $row = ['employee_id' => $employee->nip, 'full_name' => $employee->name, 'kode_kantor_detail' => $office->code];
        Http::fake([$url => Http::sequence()
            ->push(['status' => 200, 'data' => [[...$row, 'email' => 'invalid', 'telp' => 'invalid', 'tgl_lhr' => '0000-00-00']]])
            ->push(['status' => 200, 'data' => [[
                ...$row, 'email' => null, 'telp' => ' ', 'tgl_lhr' => null, 'job_position' => null,
                'unit_kerja' => 'Divisi SDM', 'level' => 'Supervisor', 'group_jabatan' => 'Manajemen',
            ]]])]);

        $this->artisan('simpeg:sync')->assertSuccessful();
        $this->assertDatabaseHas('employees', ['id' => $employee->id, ...$previous]);

        $this->artisan('simpeg:sync')->assertSuccessful();
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id, 'email' => null, 'phone' => null, 'birthday_month_day' => null, 'position' => null,
            'work_unit' => 'Divisi SDM', 'job_level' => 'Supervisor', 'job_group' => 'Manajemen',
        ]);
    }

    public function test_api_sync_applies_a_registered_office_transfer_once(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(4, 0));
        $url = 'https://simpeg.test/api/simpeg/list-pegawai-aktif';
        config(['hadir.simpeg_driver' => 'api', 'hadir.simpeg_api' => ['url' => $url, 'app' => 'test', 'token' => 'test']]);
        $previousOffice = Office::factory()->create(['code' => '000000']);
        $newOffice = Office::factory()->create(['code' => '002000']);
        $employee = Employee::factory()->create(['office_id' => $previousOffice->id, 'synced_at' => now()->subDay()]);
        $previousPoint = AttendanceLocation::factory()->create(['office_id' => $previousOffice->id]);
        $newPoint = AttendanceLocation::factory()->create(['office_id' => $newOffice->id]);
        $previousPlacement = [
            'employee_id' => $employee->id, 'office_id' => $previousOffice->id,
            'valid_from' => '2026-12-01', 'valid_until' => null,
        ];
        DB::table('employee_assignments')->insert($previousPlacement);
        Http::fake([$url => Http::response(['status' => 200, 'data' => [[
            'employee_id' => $employee->nip, 'full_name' => $employee->name,
            'kode_kantor_detail' => '2000',
        ]]])]);

        $this->artisan('simpeg:sync')->assertSuccessful();
        $this->artisan('simpeg:sync')->assertSuccessful();

        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'user_id' => $employee->user_id, 'office_id' => $newOffice->id]);
        $this->assertDatabaseHas('employee_assignments', [...$previousPlacement, 'valid_until' => '2026-12-19']);
        $this->assertDatabaseHas('employee_assignments', [
            'employee_id' => $employee->id, 'office_id' => $newOffice->id,
            'valid_from' => '2026-12-19', 'valid_until' => null,
        ]);
        $this->assertDatabaseCount('employee_assignments', 2);

        $locations = app(EmployeeLocationService::class)->forEmployee($employee->fresh());
        $this->assertSame($newOffice->id, $locations['default_office']['office_id']);
        $this->assertSame([$newPoint->id], array_column($locations['office_locations'], 'id'));
        $this->assertNotContains($previousPoint->id, array_column($locations['office_locations'], 'id'));
    }

    public function test_api_sync_keeps_existing_statuses_when_the_active_roster_is_incomplete(): void
    {
        $url = 'https://simpeg.test/api/simpeg/list-pegawai-aktif';
        config(['hadir.simpeg_driver' => 'api', 'hadir.simpeg_api' => ['url' => $url, 'app' => 'test', 'token' => 'test']]);
        [$present, $missing, $otherMissing] = Employee::factory()->count(3)->create(['synced_at' => now()]);
        $row = ['employee_id' => $present->nip, 'full_name' => 'Nama dari API', 'kode_kantor_detail' => '999999'];
        Http::fake([$url => Http::sequence()
            ->push(['status' => 200, 'data' => []])
            ->push(['status' => 200, 'data' => [$row], 'meta' => ['total' => 3]])
            ->push(['status' => 200, 'data' => [$row]])]);

        $this->artisan('simpeg:sync')->assertFailed();
        $this->artisan('simpeg:sync')->expectsOutputToContain('Daftar aktif SIMPEG tampak tidak lengkap')->assertFailed();
        $this->artisan('simpeg:sync')->expectsOutputToContain('Daftar aktif SIMPEG tampak tidak lengkap')->assertFailed();

        $this->assertTrue($missing->fresh()->active);
        $this->assertTrue($otherMissing->fresh()->active);
        $this->assertSame($present->name, $present->fresh()->name);
    }

    public function test_cron_reports_api_status_without_disclosing_the_error_body(): void
    {
        $url = 'https://simpeg.test/roster';
        config(['hadir.simpeg_driver' => 'api', 'hadir.simpeg_api' => ['url' => $url, 'app' => 'test', 'token' => 'test']]);
        Http::fake([$url => Http::response(['message' => 'private response'], 401)]);

        $this->artisan('simpeg:sync')->expectsOutputToContain('HTTP 401')->assertFailed();
        $status = app(SimpegService::class)->status();
        $this->assertSame('failed', $status['state']);
        $this->assertStringContainsString('HTTP 401', $status['failure']);
        $this->assertStringNotContainsString('private response', json_encode($status));
    }
}
