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

    public function test_sync_is_scheduled_every_five_minutes_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'simpeg:sync'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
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
