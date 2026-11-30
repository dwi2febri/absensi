<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleMapsLocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_editor_receives_browser_map_configuration_without_creating_locations(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Office::factory()->create();
        config(['hadir.google_maps_browser_key' => 'test-browser-key', 'hadir.google_maps_map_id' => 'test-map-id', 'hadir.face_token' => 'private-provider-secret']);
        $this->withoutVite();

        $this->actingAs($admin)->get('/admin/offices')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.mapConfig.apiKey', 'test-browser-key')->where('data.mapConfig.mapId', 'test-map-id')->has('data.locations', 0))->assertDontSee('private-provider-secret');
        $this->get('/admin/employees')->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.mapConfig.apiKey', 'test-browser-key')->where('data.mapConfig.mapId', 'test-map-id'));

        $this->assertDatabaseCount('attendance_locations', 0);
    }

    public function test_google_map_editor_requires_authentication(): void
    {
        config(['hadir.google_maps_browser_key' => 'test-browser-key']);

        $this->get('/admin/offices')->assertRedirect('/login')->assertDontSee('test-browser-key');
    }

    public function test_selected_coordinates_and_radius_are_saved_and_return_selected_location_id(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();

        $this->actingAs($admin)->post('/admin/locations', ['office_id' => $office->id, 'name' => 'Titik dipilih di peta', 'latitude' => -7.055, 'longitude' => 110.415, 'radius_m' => 150, 'active' => true])->assertRedirect('/admin/offices')->assertSessionHas('success', 'Titik absensi disimpan.')->assertSessionHas('saved_location_id', fn ($id) => $id === AttendanceLocation::first()->id);

        $this->assertDatabaseHas('attendance_locations', ['office_id' => $office->id, 'radius_m' => 150, 'name' => 'Titik dipilih di peta']);
        $this->assertSame(-7.055, AttendanceLocation::first()->latitude);
        $this->assertSame(110.415, AttendanceLocation::first()->longitude);
        $this->assertDatabaseHas('audit_logs', ['action' => 'location.save']);
    }

    public static function invalidRadii(): array
    {
        return ['zero' => [0], 'below minimum' => [9], 'above maximum' => [2001]];
    }

    #[DataProvider('invalidRadii')]
    public function test_invalid_radius_is_rejected_without_saving(int $radius): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();

        $this->actingAs($admin)->post('/admin/locations', ['office_id' => $office->id, 'name' => 'Titik', 'latitude' => -7, 'longitude' => 110, 'radius_m' => $radius, 'active' => true])->assertSessionHasErrors('radius_m');

        $this->assertDatabaseCount('attendance_locations', 0);
    }

    public function test_zero_coordinates_are_valid_and_minimum_radius_is_accepted(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create();

        $this->actingAs($admin)->post('/admin/locations', ['office_id' => $office->id, 'name' => 'Titik nol', 'latitude' => 0, 'longitude' => 0, 'radius_m' => 10, 'active' => true])->assertSessionHasNoErrors()->assertRedirect();

        $location = AttendanceLocation::first();
        $this->assertSame(0.0, $location->latitude);
        $this->assertSame(0.0, $location->longitude);
        $this->assertSame(10, $location->radius_m);
    }

    public function test_radius_update_keeps_the_same_location_id(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $location = AttendanceLocation::factory()->create();

        $this->actingAs($admin)->put('/admin/locations/'.$location->id, ['office_id' => $location->office_id, 'name' => $location->name, 'latitude' => -7, 'longitude' => 110.4, 'radius_m' => 2000, 'active' => true])->assertSessionHasNoErrors()->assertRedirect('/admin/offices')->assertSessionHas('saved_location_id', $location->id);

        $this->assertDatabaseCount('attendance_locations', 1);
        $this->assertDatabaseHas('attendance_locations', ['id' => $location->id, 'radius_m' => 2000]);
    }
}
