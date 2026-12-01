<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\EmployeePhotos;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class EmployeePhotosTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_import_matches_simpeg_id_and_skips_ambiguous_and_non_image_entries(): void
    {
        $disk = Storage::fake('local');
        $employee = Employee::factory()->create(['simpeg_id' => '132-042']);
        $ambiguous = Employee::factory()->create(['simpeg_id' => '135-026']);
        $prefixed = Employee::factory()->create(['simpeg_id' => '027-012']);
        $portrait = UploadedFile::fake()->image('portrait.jpg', 500, 400)->getContent();
        $different = UploadedFile::fake()->image('different.jpg', 60, 80)->getContent();
        $archive = $disk->path('fixture.zip');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archive, ZipArchive::CREATE));
        $zip->addFromString('foto/132-042.jpeg', $portrait);
        $zip->addFromString('foto/foto_132-042_1760000000.jpg', $different);
        $zip->addFromString('foto/135-026.jpg', $portrait);
        $zip->addFromString('foto/135-026.jpeg', $different);
        $zip->addFromString('foto/O-027-012.jpg', $portrait);
        $zip->addFromString('foto/027-012.php', 'invalid');
        $zip->close();

        $this->artisan('employees:import-photos', ['archive' => $archive])->assertSuccessful();
        $disk->assertMissing(EmployeePhotos::path($employee->id));
        $this->artisan('employees:import-photos', ['archive' => $archive, '--apply' => true])->assertSuccessful();
        $disk->assertMissing([EmployeePhotos::path($ambiguous->id), EmployeePhotos::path($prefixed->id)]);
        $size = getimagesizefromstring($disk->get(EmployeePhotos::path($employee->id)));
        $this->assertSame([320, 256], array_slice($size, 0, 2));
    }

    public function test_employee_photo_requires_authentication_and_own_account(): void
    {
        $disk = Storage::fake('local');
        $employee = Employee::factory()->create();
        $otherEmployee = Employee::factory()->create();
        $disk->put(EmployeePhotos::path($employee->id), UploadedFile::fake()->image('employee.jpg')->getContent());
        $url = '/api/v1/me/photo/'.$employee->id;

        $this->getJson($url)->assertUnauthorized();
        $otherToken = User::findOrFail($otherEmployee->user_id)->createToken('mobile')->plainTextToken;
        $this->withToken($otherToken)->getJson($url)->assertNotFound();
        auth()->forgetGuards();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $profile = $this->withToken($token)->getJson('/api/v1/me')->assertOk()->json();
        $this->assertStringStartsWith('me/photo/'.$employee->id.'?v=', $profile['data']['photo_path']);
        $this->withToken($token)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_request_list_includes_private_profile_photos_and_null_for_missing_photos(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $withPhoto = Employee::factory()->create();
        $withoutPhoto = Employee::factory()->create();
        Employee::factory()->create();
        $disk->put(EmployeePhotos::path($withPhoto->id), UploadedFile::fake()->image('profile.jpg')->getContent());
        foreach ([$withPhoto, $withoutPhoto] as $employee) {
            EmployeeRequest::create([
                'employee_id' => $employee->id, 'office_id' => $employee->office_id,
                'approver_id' => $admin->id, 'type' => 'cuti', 'status' => 'submitted',
                'start_date' => '2026-12-01', 'end_date' => '2026-12-01',
                'duration' => 1, 'reason' => 'Keperluan keluarga',
            ]);
        }
        $this->withoutVite();
        $response = $this->actingAs($admin)->get('/admin/requests')->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component('Admin')->has('data.rows.data', 2)->has('data.employees', 2));
        $employees = collect($response->inertiaProps('data.employees'))->keyBy('id');
        $photoUrl = $employees[$withPhoto->id]['photo_url'];
        $this->assertStringStartsWith('/admin/employees/'.$withPhoto->id.'/photo?v=', $photoUrl);
        $this->assertNull($employees[$withoutPhoto->id]['photo_url']);
        $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_admin_cannot_read_photos_outside_office_scope(): void
    {
        $disk = Storage::fake('local');
        $employee = Employee::factory()->create();
        $disk->put(EmployeePhotos::path($employee->id), UploadedFile::fake()->image('employee.jpg')->getContent());
        $url = route('employees.photo', ['employee' => $employee]);
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))
            ->get($url)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }
}
