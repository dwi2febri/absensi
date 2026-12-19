<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NationalHolidayService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NationalHolidaySyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function payload(): array
    {
        return array_map(fn ($day) => ['holiday_date' => '2026-01-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), 'holiday_name' => 'Libur '.$day, 'is_national_holiday' => true], range(1, 10));
    }

    public function test_sync_excludes_regional_and_joint_leave_and_preserves_manual_overrides(): void
    {
        Http::preventStrayRequests();
        $rows = [...$this->payload(), ['holiday_date' => '2026-02-01', 'holiday_name' => 'Daerah', 'is_national_holiday' => false], ['holiday_date' => '2026-02-02', 'holiday_name' => 'Cuti Bersama', 'is_national_holiday' => true]];
        Http::fake(['*' => Http::response($rows)]);
        DB::table('holidays')->insert(['date' => '2026-01-01', 'name' => 'Manual']);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2026));
        $this->assertSame(9, DB::table('holidays')->where('source', 'national-api')->count());
        $this->assertDatabaseMissing('holidays', ['date' => '2026-02-01']);
        $this->assertDatabaseMissing('holidays', ['date' => '2026-02-02']);
        $this->assertDatabaseHas('holidays', ['date' => '2026-12-24', 'source' => 'national-collective-leave']);
        $this->assertDatabaseHas('holidays', ['date' => '2026-01-01', 'name' => 'Manual', 'source' => null]);
        $this->assertDatabaseHas('holiday_syncs', ['year' => 2026, 'status' => 'success']);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2026));
        Http::assertSentCount(1);
    }

    public function test_secondary_provider_is_used_when_primary_fails(): void
    {
        config(['hadir.holiday_sources' => ['Primary' => 'https://primary.test/{year}', 'Backup' => 'https://backup.test/{year}']]);
        $backup = array_map(fn ($item) => ['date' => $item['holiday_date'], 'description' => $item['holiday_name']], $this->payload());
        Http::fake(['primary.test/*' => Http::response([], 503), 'backup.test/*' => Http::response($backup)]);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2026));
        $this->assertDatabaseHas('holiday_syncs', ['year' => 2026, 'provider' => 'Backup']);
        $this->assertSame(10, DB::table('holidays')->where('source', 'national-api')->count());
    }

    public function test_outage_or_incomplete_payload_keeps_last_successful_data(): void
    {
        Http::fakeSequence()->push($this->payload())->push([])->push([]);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2026));
        $success = DB::table('holiday_syncs')->value('last_success_at');
        $this->assertFalse(app(NationalHolidayService::class)->sync(2026, true));
        $this->assertSame(10, DB::table('holidays')->where('source', 'national-api')->count());
        $this->assertSame($success, DB::table('holiday_syncs')->value('last_success_at'));
        $this->assertDatabaseHas('holiday_syncs', ['status' => 'failed']);
    }

    public function test_invalid_dates_are_rejected_and_valid_refresh_removes_obsolete_api_days(): void
    {
        $invalid = $this->payload();
        $invalid[0]['holiday_date'] = '2027-01-01';
        $replacement = $this->payload();
        $replacement[0]['holiday_date'] = '2026-03-01';
        Http::fakeSequence()->push($this->payload())->push($invalid)->push($invalid)->push($replacement);
        app(NationalHolidayService::class)->sync(2026);
        $this->assertFalse(app(NationalHolidayService::class)->sync(2026, true));
        $this->assertSame(10, DB::table('holidays')->where('source', 'national-api')->count());
        $this->assertTrue(app(NationalHolidayService::class)->sync(2026, true));
        $this->assertDatabaseMissing('holidays', ['date' => '2026-01-01']);
        $this->assertDatabaseHas('holidays', ['date' => '2026-03-01']);
    }

    public function test_only_global_admin_can_refresh_holidays(): void
    {
        Http::fake();
        $user = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($user)->post('/admin/holidays/sync', ['year' => 2026])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_official_source_handles_multi_day_holidays_and_preserves_verified_collective_leave(): void
    {
        $verified = json_decode(file_get_contents(database_path('seeders/data/national-holidays-verified.json')), true)['2027'];
        $months = ['01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '05' => 'Mei', '06' => 'Juni', '08' => 'Agustus', '12' => 'Desember'];
        $html = '<h1>Pemerintah Tetapkan 18 Hari Libur Nasional Tahun 2027</h1><p>Hari Libur Nasional Tahun 2027:</p>';
        foreach ($verified['holidays'] as $row) {
            if ($row['date'] === '2027-03-11') {
                continue;
            }
            $day = $row['date'] === '2027-03-10' ? '10&#8211;11' : (int) substr($row['date'], 8, 2);
            $html .= '<p>- '.$day.' '.$months[substr($row['date'], 5, 2)].' (Hari): '.$row['description'].'</p>';
        }
        $html .= '<p>Cuti Bersama Tahun 2027:</p><p>- 5 Februari (Jumat): Imlek</p>';
        Http::fake(['*' => Http::response($html)]);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2027));
        $this->assertSame(18, DB::table('holidays')->where('source', 'national-api')->count());
        $this->assertDatabaseHas('holidays', ['date' => '2027-03-08']);
        $this->assertDatabaseHas('holidays', ['date' => '2027-03-11']);
        $this->assertDatabaseHas('holidays', ['date' => '2027-03-28']);
        $this->assertDatabaseHas('holidays', ['date' => '2027-02-05', 'source' => 'national-collective-leave']);
        $this->assertDatabaseHas('holiday_syncs', ['provider' => 'Kemenko PMK (SKB)']);
    }

    public function test_verified_government_backup_is_used_if_online_sources_are_unavailable(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->assertTrue(app(NationalHolidayService::class)->sync(2027));
        $this->assertSame(18, DB::table('holidays')->where('source', 'national-api')->count());
        $this->assertDatabaseHas('holiday_syncs', ['provider' => 'SKB terverifikasi (cadangan)']);
        $this->assertDatabaseHas('holidays', ['date' => '2027-03-09', 'source' => 'national-collective-leave']);
    }
}
