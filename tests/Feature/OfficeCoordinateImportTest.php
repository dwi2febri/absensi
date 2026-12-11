<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OfficeCoordinateImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function prepareOffices(): void
    {
        foreach (json_decode(file_get_contents(database_path('seeders/data/office-coordinates.json')), true) as $row) {
            Office::factory()->create(['code' => $row['code'], 'name' => $row['name'], 'type' => str_ends_with($row['code'], '000') ? 'KC' : 'KK']);
        }
    }

    public function test_dry_run_does_not_create_locations(): void
    {
        $this->prepareOffices();
        $this->artisan('offices:import-coordinates')->assertSuccessful();
        $this->assertDatabaseCount('attendance_locations', 0);
    }

    public function test_import_matches_actual_office_names_is_repeatable_and_flags_conflicts(): void
    {
        $this->prepareOffices();
        $this->artisan('offices:import-coordinates', ['--apply' => true])->assertSuccessful();
        $this->artisan('offices:import-coordinates', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('attendance_locations', 134);
        $this->assertSame(3, AttendanceLocation::where('requires_review', true)->where('active', false)->count());
        $this->assertSame(129, AttendanceLocation::where('active', true)->count());
        $office = Office::where('code', '002003')->firstOrFail();
        $this->assertDatabaseHas('attendance_locations', ['office_id' => $office->id, 'latitude' => -6.704077, 'longitude' => 111.339020]);
        $this->assertDatabaseHas('attendance_locations', ['office_id' => Office::where('code', '023002')->value('id'), 'active' => false]);
        $this->assertDatabaseHas('attendance_locations', ['office_id' => Office::where('code', '025000')->value('id'), 'latitude' => -6.889881, 'longitude' => 109.378724]);
    }

    public function test_import_preserves_previously_configured_coordinates_and_radius(): void
    {
        $this->prepareOffices();
        $office = Office::where('code', '001000')->firstOrFail();
        $location = AttendanceLocation::create(['office_id' => $office->id, 'name' => 'Manual', 'latitude' => -7, 'longitude' => 110, 'radius_m' => 250, 'active' => true]);
        $this->artisan('offices:import-coordinates', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('attendance_locations', 134);
        $this->assertSame(250, $location->fresh()->radius_m);
        $this->assertSame(-7.0, $location->fresh()->latitude);
    }

    public function test_mismatched_office_aborts_entire_import_before_writing(): void
    {
        $this->prepareOffices();
        Office::where('code', '028004')->update(['name' => 'Nama berbeda']);
        $this->artisan('offices:import-coordinates', ['--apply' => true])->assertFailed();
        $this->assertDatabaseCount('attendance_locations', 0);
    }

    public function test_flagged_coordinate_requires_confirmation_to_activate(): void
    {
        $office = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $location = AttendanceLocation::create(['office_id' => $office->id, 'name' => 'Titik', 'latitude' => -7, 'longitude' => 110, 'radius_m' => 100, 'active' => false, 'requires_review' => true, 'source_note' => 'Alamat berbeda']);
        $payload = ['office_id' => $office->id, 'name' => 'Titik', 'latitude' => -7.1, 'longitude' => 110.1, 'radius_m' => 100, 'active' => true];
        $this->actingAs($admin)->put('/admin/locations/'.$location->id, $payload)->assertSessionHasErrors('coordinates_confirmed');
        $this->assertTrue($location->fresh()->requires_review);
        $this->assertFalse($location->fresh()->active);
        $this->put('/admin/locations/'.$location->id, [...$payload, 'coordinates_confirmed' => true])->assertSessionHasNoErrors();
        $this->assertFalse($location->fresh()->requires_review);
        $this->assertTrue($location->fresh()->active);
        $this->assertSame('Alamat berbeda', $location->fresh()->source_note);
    }

    public function test_excel_migration_updates_existing_office_point_without_changing_its_identity_or_status(): void
    {
        $office = Office::factory()->create(['code' => '000000']);
        $point = AttendanceLocation::factory()->create(['office_id' => $office->id, 'radius_m' => 300, 'requires_review' => true, 'active' => false]);
        $assignment = AttendanceLocation::factory()->create(['office_id' => $office->id, 'assignment_only' => true])->refresh();
        $tawangmangu = AttendanceLocation::factory()->create(['office_id' => Office::factory()->create(['code' => '010007'])->id])->refresh();
        Office::factory()->create(['code' => '000005']);
        $migration = require database_path('migrations/2026_12_11_114550_update_office_attendance_coordinates_from_export.php');

        $migration->up();

        $this->assertDatabaseCount('attendance_locations', 3);
        $this->assertDatabaseHas('attendance_locations', [
            'id' => $point->id, 'office_id' => $office->id, 'name' => $point->name, 'latitude' => -6.9752363,
            'longitude' => 110.4158259, 'radius_m' => 300, 'active' => false, 'requires_review' => true,
        ]);
        $this->assertEquals($assignment->getAttributes(), $assignment->fresh()->getAttributes());
        $this->assertEquals($tawangmangu->getAttributes(), $tawangmangu->fresh()->getAttributes());
        $audit = json_decode(DB::table('audit_logs')->where('action', 'office.coordinates.refresh_from_export')->value('changes'), true);
        $this->assertSame(1, $audit['updated']);
        $this->assertContains('000005', $audit['without_existing_location']);
    }

    public function test_excel_migration_ignores_invalid_duplicate_rows_and_skips_ambiguous_points(): void
    {
        $semarang = Office::factory()->create(['code' => '000001']);
        $name = 'Titik absensi Kantor Wilayah Semarang';
        $valid = AttendanceLocation::factory()->create([
            'office_id' => $semarang->id, 'name' => $name, 'latitude' => -6.90039, 'longitude' => 110.6285, 'radius_m' => 250,
        ]);
        $invalid = AttendanceLocation::factory()->create(['office_id' => $semarang->id, 'name' => $name, 'latitude' => 85, 'longitude' => 85, 'radius_m' => 99])->refresh();
        $solo = Office::factory()->create(['code' => '000002']);
        AttendanceLocation::factory()->count(2)->create(['office_id' => $solo->id, 'name' => 'Titik absensi Kantor Wilayah Solo Raya', 'radius_m' => 250]);
        $migration = require database_path('migrations/2026_12_11_114550_update_office_attendance_coordinates_from_export.php');

        $migration->up();

        $this->assertSame(250, $valid->fresh()->radius_m);
        $this->assertEquals($invalid->getAttributes(), $invalid->fresh()->getAttributes());
        $this->assertSame([250, 250], AttendanceLocation::where('office_id', $solo->id)->orderBy('id')->pluck('radius_m')->all());
        $audit = json_decode(DB::table('audit_logs')->where('action', 'office.coordinates.refresh_from_export')->value('changes'), true);
        $this->assertSame(['000002'], $audit['ambiguous_location']);
    }

    public function test_regional_migration_fills_missing_default_points_once(): void
    {
        $semarang = Office::factory()->create(['code' => '000001', 'type' => 'KW']);
        $solo = Office::factory()->create(['code' => '000002', 'type' => 'KW']);
        $banyumas = Office::factory()->create(['code' => '000003', 'type' => 'KW']);
        $pekalongan = Office::factory()->create(['code' => '000004', 'type' => 'KW']);
        $outside = Office::factory()->create(['code' => '000005', 'type' => 'KW']);
        AttendanceLocation::factory()->create(['office_id' => $semarang->id, 'assignment_only' => true]);
        $existing = AttendanceLocation::factory()->create(['office_id' => $pekalongan->id, 'radius_m' => 250]);
        $migration = require database_path('migrations/2026_12_11_115836_fill_missing_regional_office_attendance_locations.php');

        $migration->up();
        $migration->up();

        $this->assertDatabaseCount('attendance_locations', 5);
        $this->assertDatabaseHas('attendance_locations', [
            'office_id' => $semarang->id, 'latitude' => -6.90039, 'longitude' => 110.6285, 'radius_m' => 100,
            'assignment_only' => false, 'active' => true, 'requires_review' => false,
        ]);
        $this->assertDatabaseHas('attendance_locations', [
            'office_id' => $solo->id, 'latitude' => -7.647159, 'longitude' => 110.8339467, 'radius_m' => 100,
        ]);
        $this->assertDatabaseHas('attendance_locations', [
            'office_id' => $banyumas->id, 'latitude' => -7.397092, 'longitude' => 109.696577, 'radius_m' => 99,
        ]);
        $this->assertSame(250, $existing->fresh()->radius_m);
        $this->assertDatabaseMissing('attendance_locations', ['office_id' => $outside->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'office.coordinates.fill_regional_locations')->count());
    }
}
