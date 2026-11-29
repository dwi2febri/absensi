<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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
}
