<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\Office;
use App\Models\User;
use App\Services\ApiError;
use App\Services\FacePhotoMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MobileFaceRegistrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['hadir.face_url' => null, 'hadir.face_token' => null]);
    }

    private function acceptFacePhoto(int $count = 1): void
    {
        $matcher = $this->partialMock(FacePhotoMatcher::class);
        $matcher->shouldReceive('available')->andReturnFalse();
        $matcher->shouldReceive('validateRegistration')->times($count);
    }

    private function client(string $platform = 'android'): array
    {
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $device = EmployeeDevice::create(['employee_id' => $employee->id, 'device_id' => 'phone-'.$employee->id, 'name' => 'Phone', 'platform' => $platform, 'active' => true]);
        $this->withToken($token);

        return [$employee, $device, $token];
    }

    private function payload(EmployeeDevice $device): array
    {
        $challenge = $this->postJson('/api/v1/face/registration-challenges', ['device_id' => $device->device_id])->assertOk()->json();

        return ['challenge_id' => $challenge['challenge_id'], 'device_id' => $device->device_id, 'consent' => '1', 'attachment' => UploadedFile::fake()->image('face.jpg', 480, 640)];
    }

    public function test_first_login_photo_is_registered_from_mobile_without_provider_and_stays_encrypted(): void
    {
        $this->acceptFacePhoto();
        Storage::fake('local');
        Http::preventStrayRequests();
        [$employee, $device] = $this->client();
        $this->getJson('/api/v1/me')->assertJsonPath('onboarding.requires_registration', true);
        $payload = $this->payload($device);
        $landscape = UploadedFile::fake()->image('landscape.jpg', 640, 480)->getContent();
        $exif = "Exif\0\0".hex2bin('49492a0008000000010012010300010000000600000000000000');
        $jpeg = substr($landscape, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($landscape, 2);
        Storage::disk('local')->put('orientation-fixture.jpg', $jpeg);
        $payload['attachment'] = new UploadedFile(Storage::disk('local')->path('orientation-fixture.jpg'), 'face.jpg', 'image/jpeg', null, true);
        $this->postJson('/api/v1/face/registration-photos', $payload)->assertOk()
            ->assertJsonPath('data.registration_complete', true)->assertJsonPath('data.status', 'photo_registered')
            ->assertJsonPath('data.enrolled', false)->assertJsonPath('data.provider_available', false)
            ->assertJsonMissingPath('data.encrypted_path');
        $row = DB::table('face_registration_photos')->where('employee_id', $employee->id)->sole();
        Storage::disk('local')->assertExists($row->encrypted_path);
        $encrypted = Storage::disk('local')->get($row->encrypted_path);
        $this->assertStringNotContainsString('JFIF', $encrypted);
        $storedPhoto = base64_decode(Crypt::decryptString($encrypted));
        $this->assertStringStartsWith("\xFF\xD8", $storedPhoto);
        $this->assertSame([480, 640], array_slice(getimagesizefromstring($storedPhoto), 0, 2));
        $this->assertDatabaseHas('face_enrollment_challenges', ['id' => $payload['challenge_id'], 'outcome' => 'photo_registered']);
        $this->getJson('/api/v1/me')->assertJsonPath('onboarding.requires_registration', false);
        $this->postJson('/api/v1/attendance/challenges', ['device_id' => $device->device_id, 'action' => 'check-in'])->assertForbidden()->assertJsonPath('error.code', 'FACE_ENROLLMENT_REQUIRED');
        $this->assertDatabaseCount('face_enrollments', 0);
    }

    public function test_registration_accepts_a_json_photo_after_rejecting_missing_or_invalid_uploads(): void
    {
        $this->acceptFacePhoto();
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $payload = $this->payload($device);
        $photo = $payload['attachment']->getContent();
        unset($payload['attachment']);

        $this->postJson('/api/v1/face/registration-photos', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['attachment' => 'Foto wajah belum diterima server. Ambil ulang foto dan coba lagi.']);
        $this->postJson('/api/v1/face/registration-photos', [...$payload, 'capture' => base64_encode('bukan foto')])
            ->assertUnprocessable()->assertJsonPath('error.code', 'FACE_PHOTO_INVALID');
        $this->postJson('/api/v1/face/registration-photos', [...$payload, 'capture' => base64_encode($photo)])
            ->assertOk()->assertJsonPath('data.registration_complete', true);

        $this->assertDatabaseHas('face_registration_photos', ['employee_id' => $employee->id, 'platform' => 'android']);
    }

    public function test_browser_can_log_in_and_register_its_face_photo(): void
    {
        $this->acceptFacePhoto();
        Storage::fake('local');
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $user->update(['password' => bcrypt('password-for-test')]);
        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $employee->nip,
            'password' => 'password-for-test',
            'device_name' => 'Ruang Hadir Web',
            'device' => ['device_id' => 'browser-one', 'platform' => 'web', 'name' => 'Web'],
        ])->assertOk();
        $this->withToken($response->json('token'));
        $device = EmployeeDevice::where('employee_id', $employee->id)->where('platform', 'web')->sole();
        $this->postJson('/api/v1/face/registration-photos', $this->payload($device))
            ->assertOk()->assertJsonPath('data.registration_complete', true);
        $this->assertDatabaseHas('face_registration_photos', ['employee_id' => $employee->id, 'platform' => 'web']);
    }

    public function test_admin_can_correct_an_existing_photo_without_resetting_registration(): void
    {
        $this->acceptFacePhoto();
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $this->postJson('/api/v1/face/registration-photos', $this->payload($device))->assertOk();
        $originalPath = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');
        auth()->forgetGuards();
        $url = '/admin/employees/'.$employee->id.'/face-enrollment/photo/rotate';
        $this->withHeader('Authorization', '')->postJson($url, ['degrees' => 90])->assertUnauthorized();
        $this->actingAs(User::findOrFail($employee->user_id))->postJson($url, ['degrees' => 90])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))->postJson($url, ['degrees' => 90])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson($url, ['degrees' => 45])->assertUnprocessable();
        $this->post($url, ['degrees' => 90])->assertRedirect()->assertSessionHasNoErrors();
        $row = DB::table('face_registration_photos')->where('employee_id', $employee->id)->sole();
        $this->assertNotSame($originalPath, $row->encrypted_path);
        Storage::disk('local')->assertMissing($originalPath);
        $storedPhoto = base64_decode(Crypt::decryptString(Storage::disk('local')->get($row->encrypted_path)));
        $this->assertSame([640, 480], array_slice(getimagesizefromstring($storedPhoto), 0, 2));
        $this->assertDatabaseHas('audit_logs', ['action' => 'face.photo_rotated', 'subject' => (string) $employee->id]);
        $this->assertDatabaseCount('face_registration_photos', 1);
    }

    public function test_ios_registration_is_visible_read_only_in_admin_and_cannot_be_overwritten(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 00:53:00', 'UTC'));
        $this->acceptFacePhoto();
        Storage::fake('local');
        [$employee, $device] = $this->client('ios');
        $payload = $this->payload($device);
        $this->postJson('/api/v1/face/registration-photos', $payload)->assertOk();
        $this->postJson('/api/v1/face/registration-photos', $payload)->assertConflict();
        $this->assertDatabaseCount('face_registration_photos', 1);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:45:00', 'UTC'));
        DB::table('face_verification_attempts')->insert([
            'employee_id' => $employee->id, 'challenge_id' => 'uji-absensi', 'outcome' => 'FACE_MISMATCH',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        auth()->forgetGuards();
        $photoUrl = route('employees.face-photo', $employee, absolute: false);
        $this->withHeader('Authorization', '')->getJson($photoUrl)->assertUnauthorized();
        $this->actingAs(User::findOrFail($employee->user_id))->get($photoUrl)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))
            ->get($photoUrl)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->getJson('/admin/employees/'.$employee->id.'/face-enrollment')->assertOk()
            ->assertJsonPath('data.status', 'photo_registered')->assertJsonPath('data.registration.platform', 'ios')
            ->assertJsonPath('data.photo_url', $photoUrl)
            ->assertJsonPath('data.registration.source', 'mobile')->assertJsonPath('data.registration.liveness_verified_at', null)
            ->assertJsonPath('data.registration.registered_at', '2026-12-12T00:53:00.000000Z')
            ->assertJsonPath('data.history.0.kind', 'attendance')->assertJsonPath('data.history.0.created_at', '2026-12-14T00:45:00.000000Z')
            ->assertJsonPath('data.history.1.kind', 'enrollment')->assertJsonPath('data.history.1.created_at', '2026-12-12T00:53:00.000000Z')
            ->assertDontSee('encrypted_path')->assertDontSee('face-registrations/');
        $preview = $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
        $row = DB::table('face_registration_photos')->where('employee_id', $employee->id)->sole();
        $this->assertSame(base64_decode(Crypt::decryptString(Storage::disk('local')->get($row->encrypted_path))), $preview->getContent());

        $notRegistered = Employee::factory()->create();
        $this->get(route('employees.face-photo', $notRegistered))->assertNotFound();
        $this->get('/admin/employees?face_status=missing&location_status=missing')
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.id', $notRegistered->id));
        $this->get('/admin/employees?face_status=registered')
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)->where('data.rows.data.0.id', $employee->id));
        $this->postJson('/admin/employees/'.$employee->id.'/face-enrollment', $payload)->assertMethodNotAllowed();
    }

    public function test_employee_directory_face_and_device_counts_follow_filters_and_admin_scope(): void
    {
        $this->withoutVite();
        $office = Office::factory()->create(['type' => 'KP']);
        $otherOffice = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert([
            ['user_id' => $admin->id, 'office_id' => $office->id],
            ['user_id' => $admin->id, 'office_id' => $otherOffice->id],
        ]);
        $registered = Employee::factory()->create(['office_id' => $office->id]);
        $inactive = Employee::factory()->create(['office_id' => $office->id, 'active' => false]);
        $missing = Employee::factory()->create(['office_id' => $office->id]);
        $other = Employee::factory()->create(['office_id' => $otherOffice->id]);
        $outside = Employee::factory()->create();
        DB::table('face_enrollments')->insert(array_map(fn (Employee $employee) => [
            'employee_id' => $employee->id, 'provider_reference' => 'test-'.$employee->id, 'enrolled_by' => $admin->id,
        ], [$registered, $inactive, $other, $outside]));
        DB::table('face_registration_photos')->insert([
            'employee_id' => $registered->id, 'encrypted_path' => 'demo.enc',
            'device_id' => 'demo', 'platform' => 'android', 'consent_accepted_at' => now(),
        ]);
        DB::table('employee_devices')->insert([
            ['employee_id' => $registered->id, 'device_id' => 'android-1', 'name' => 'Android', 'platform' => 'android', 'active' => true],
            ['employee_id' => $registered->id, 'device_id' => 'android-2', 'name' => 'Android lain', 'platform' => 'android', 'active' => true],
            ['employee_id' => $registered->id, 'device_id' => 'revoked', 'name' => 'Android lama', 'platform' => 'android', 'active' => false],
            ['employee_id' => $registered->id, 'device_id' => 'ios-1', 'name' => 'iPhone', 'platform' => 'ios', 'active' => true],
            ['employee_id' => $inactive->id, 'device_id' => 'inactive-web', 'name' => 'Browser', 'platform' => 'web', 'active' => true],
            ['employee_id' => $missing->id, 'device_id' => 'web-1', 'name' => 'Browser', 'platform' => 'web', 'active' => true],
            ['employee_id' => $other->id, 'device_id' => 'other-web', 'name' => 'Browser', 'platform' => 'web', 'active' => true],
            ['employee_id' => $outside->id, 'device_id' => 'outside-web', 'name' => 'Browser', 'platform' => 'web', 'active' => true],
        ]);

        $this->actingAs($admin)->get('/admin/employees')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 3)
                ->where('data.faceRegistrationCounts.registered', 2)
                ->where('data.faceRegistrationCounts.missing', 1)
                ->where('data.deviceCounts.apk', 2)->where('data.deviceCounts.pwa', 2));
        $branchFilter = '/admin/employees?branch_id=-'.$office->id;
        $this->get($branchFilter)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2)
                ->where('data.faceRegistrationCounts.registered', 1)
                ->where('data.faceRegistrationCounts.missing', 1)
                ->where('data.deviceCounts.apk', 2)->where('data.deviceCounts.pwa', 1));
        $this->get($branchFilter.'&face_status=missing')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)
                ->where('data.faceRegistrationCounts.registered', 0)
                ->where('data.faceRegistrationCounts.missing', 1)
                ->where('data.deviceCounts.apk', 0)->where('data.deviceCounts.pwa', 1));
    }

    public function test_other_employee_challenge_and_injected_employee_id_are_rejected(): void
    {
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $payload = $this->payload($device);
        [$other, $otherDevice] = $this->client();
        auth()->forgetGuards();
        $this->postJson('/api/v1/face/registration-photos', [...$payload, 'device_id' => $otherDevice->device_id])->assertForbidden();
        $ownPayload = $this->payload($otherDevice);
        $this->postJson('/api/v1/face/registration-photos', [...$ownPayload, 'employee_id' => $employee->id])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->assertDatabaseCount('face_registration_photos', 0);
        Storage::disk('local')->assertEmpty();
    }

    public function test_registered_photo_is_replaced_only_after_the_current_password_is_confirmed(): void
    {
        $this->acceptFacePhoto(2);
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $this->postJson('/api/v1/face/registration-photos', $this->payload($device))->assertOk();
        $photo = DB::table('face_registration_photos')->where('employee_id', $employee->id);
        $previousPath = $photo->value('encrypted_path');
        $replacement = $this->payload($device);

        $this->postJson('/api/v1/face/registration-photos', $replacement)
            ->assertConflict()->assertJsonPath('error.code', 'FACE_ALREADY_REGISTERED');
        $this->postJson('/api/v1/face/registration-photos', [...$replacement, 'current_password' => 'incorrect'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CURRENT_PASSWORD_INVALID');
        $this->assertSame($previousPath, $photo->value('encrypted_path'));
        Storage::disk('local')->assertExists($previousPath);

        $this->postJson('/api/v1/face/registration-photos', [...$replacement, 'current_password' => 'password'])
            ->assertOk()->assertJsonPath('data.status', 'photo_registered')->assertJsonPath('data.enrolled', false);
        $newPath = $photo->value('encrypted_path');
        $this->assertNotSame($previousPath, $newPath);
        $this->assertDatabaseCount('face_registration_photos', 1);
        Storage::disk('local')->assertExists($newPath);
        Storage::disk('local')->assertMissing($previousPath);
        $this->assertDatabaseCount('face_enrollments', 0);
    }

    public function test_initial_password_cannot_authorize_a_face_photo_replacement(): void
    {
        $this->acceptFacePhoto();
        Storage::fake('local');
        [$employee, $device] = $this->client();
        User::findOrFail($employee->user_id)->forceFill(['initial_password' => true])->save();
        auth()->forgetGuards();
        $this->postJson('/api/v1/face/registration-photos', $this->payload($device))->assertOk();
        $previousPath = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');

        $this->postJson('/api/v1/face/registration-photos', [...$this->payload($device), 'current_password' => 'password'])
            ->assertForbidden()->assertJsonPath('error.code', 'INITIAL_PASSWORD_CHANGE_REQUIRED');

        $this->assertSame([$previousPath], Storage::disk('local')->allFiles('face-registrations'));
    }

    public function test_registration_requires_consent_a_valid_photo_and_active_device(): void
    {
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $payload = $this->payload($device);
        $this->postJson('/api/v1/face/registration-photos', [...$payload, 'consent' => '0'])->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->postJson('/api/v1/face/registration-photos', [...$payload, 'attachment' => UploadedFile::fake()->create('face.jpg', 20, 'text/plain')])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $device->update(['active' => false]);
        $this->postJson('/api/v1/face/registration-photos', $payload)->assertForbidden()->assertJsonPath('error.code', 'DEVICE_NOT_ALLOWED');
        Storage::disk('local')->assertEmpty();
    }

    #[TestWith(['android'])]
    #[TestWith(['web'])]
    public function test_photo_without_a_face_is_rejected_before_storage(string $platform): void
    {
        Storage::fake('local');
        [$employee, $device] = $this->client($platform);
        $payload = $this->payload($device);
        $matcher = $this->partialMock(FacePhotoMatcher::class);
        $matcher->shouldReceive('validateRegistration')->once()->andReturnUsing(function (string $jpeg): void {
            $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg)[2]);
            ApiError::fail('FACE_QUALITY_FAILED', 'Wajah tidak terdeteksi.');
        });

        $this->postJson('/api/v1/face/registration-photos', $payload)
            ->assertUnprocessable()->assertJsonPath('error.code', 'FACE_QUALITY_FAILED');

        $this->assertDatabaseMissing('face_registration_photos', ['employee_id' => $employee->id]);
        $this->assertDatabaseHas('face_enrollment_challenges', ['id' => $payload['challenge_id'], 'used_at' => null]);
        Storage::disk('local')->assertEmpty();
    }

    public function test_missing_face_detector_blocks_registration_without_storing_the_photo(): void
    {
        Storage::fake('local');
        config(['hadir.face_photo_python' => null]);
        [$employee, $device] = $this->client();

        $this->postJson('/api/v1/face/registration-photos', $this->payload($device))
            ->assertServiceUnavailable()->assertJsonPath('error.code', 'FACE_PROVIDER_UNAVAILABLE');

        $this->assertDatabaseMissing('face_registration_photos', ['employee_id' => $employee->id]);
        Storage::disk('local')->assertEmpty();
    }

    public function test_expired_challenge_and_anonymous_registration_are_rejected(): void
    {
        Storage::fake('local');
        [$employee, $device] = $this->client();
        $payload = $this->payload($device);
        DB::table('face_enrollment_challenges')->where('id', $payload['challenge_id'])->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/face/registration-photos', $payload)->assertConflict()->assertJsonPath('error.code', 'ENROLLMENT_CHALLENGE_EXPIRED');
        auth()->forgetGuards();
        $this->withHeader('Authorization', '')->postJson('/api/v1/face/registration-photos', $payload)->assertUnauthorized();
        $this->assertDatabaseCount('face_registration_photos', 0);
        Storage::disk('local')->assertEmpty();
    }
}
