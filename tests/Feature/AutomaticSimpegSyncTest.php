<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\ReadOnlySimpegSource;
use App\Services\SimpegService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    public function test_failed_sync_retains_last_success_and_employee_profile(): void
    {
        $office = Office::factory()->create();
        $user = User::factory()->create(['password' => 'custom-password-123']);
        $employee = Employee::factory()->create(['user_id' => $user->id, 'office_id' => $office->id]);
        $originalHash = $user->password;
        config(['hadir.simpeg_driver' => 'mysql']);
        $source = $this->mock(ReadOnlySimpegSource::class);
        $source->shouldReceive('fetch')->once()->andReturn([
            ['id' => $employee->simpeg_id, 'nip' => $employee->nip, 'nama' => 'Nama Terbaru', 'kode_kantor_detail' => $office->code, 'aktif' => true],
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
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'name' => 'Nama Terbaru']);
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
}
