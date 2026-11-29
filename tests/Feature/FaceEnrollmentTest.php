<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FaceEnrollmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function client(string $platform = 'ios'): array
    {
        config(['hadir.face_url' => 'https://faces.test', 'hadir.face_token' => 'private-server-key']);
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $token = $user->createToken('test-mobile', ['mobile'])->plainTextToken;
        $device = EmployeeDevice::create(['employee_id' => $employee->id, 'device_id' => 'phone-'.$employee->id, 'name' => 'Phone', 'platform' => $platform, 'active' => true]);
        $this->withToken($token);

        return [$employee, $user, $token, $device];
    }

    private function challenge(object $device): array
    {
        return $this->postJson('/api/v1/face/enrollment-challenges', ['device_id' => $device->device_id])->assertOk()->json();
    }

    private function payload(array $challenge, object $device): array
    {
        return ['challenge_id' => $challenge['challenge_id'], 'device_id' => $device->device_id, 'capture' => 'private-sdk-capture', 'consent' => true];
    }

    private function provider(array $override = []): void
    {
        Http::preventStrayRequests();
        Http::fake(['faces.test/enroll' => fn ($request) => Http::response([...['reference' => 'private-provider-reference', 'quality_passed' => true, 'liveness_passed' => true, 'challenge' => $request['challenge']], ...$override])]);
    }

    public function test_login_and_profile_tell_mobile_to_enroll_face_on_first_access(): void
    {
        $user = User::factory()->create(['password' => 'strong-password-123']);
        Employee::factory()->create(['user_id' => $user->id]);
        $response = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'strong-password-123'])->assertOk()->assertJsonPath('onboarding.requires_enrollment', true)->assertJsonPath('onboarding.next_step', 'face_enrollment');
        $this->withToken($response->json('token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('onboarding.enrolled', false);
    }

    public function test_employee_can_register_own_face_after_quality_and_liveness_pass(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        $this->provider();
        $challenge = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($challenge, $device))->assertOk()->assertJsonPath('data.enrolled', true)->assertJsonPath('data.requires_enrollment', false)->assertJsonPath('data.next_step', 'ready')->assertDontSee('private-provider-reference');
        $this->assertDatabaseHas('face_enrollments', ['employee_id' => $employee->id, 'source' => 'mobile', 'enrolled_by' => $user->id, 'device_id' => $device->device_id]);
        $this->assertDatabaseHas('face_enrollment_challenges', ['id' => $challenge['challenge_id'], 'outcome' => 'passed']);
        Http::assertSent(fn ($request) => $request['subject'] === (string) $employee->id && $request['challenge'] === $challenge['nonce']);
        $this->getJson('/api/v1/face/enrollments')->assertJsonPath('data.enrolled', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'face.enroll_mobile']);
    }

    public function test_failed_liveness_consumes_challenge_without_registering_face(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        $this->provider(['liveness_passed' => false]);
        $challenge = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($challenge, $device))->assertUnprocessable()->assertJsonPath('error.code', 'LIVENESS_FAILED');
        $this->assertDatabaseCount('face_enrollments', 0);
        $this->assertDatabaseHas('face_enrollment_challenges', ['id' => $challenge['challenge_id'], 'outcome' => 'LIVENESS_FAILED']);
        $this->postJson('/api/v1/face/enrollments', $this->payload($challenge, $device))->assertConflict()->assertJsonPath('error.code', 'ENROLLMENT_CHALLENGE_EXPIRED');
        Http::assertSentCount(1);
    }

    public function test_invalid_quality_and_wrong_nonce_are_rejected(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        Http::fakeSequence()->push(['reference' => 'ref', 'quality_passed' => false])->push(['reference' => 'ref', 'quality_passed' => true, 'liveness_passed' => true, 'challenge' => 'wrong-nonce']);
        $first = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($first, $device))->assertUnprocessable()->assertJsonPath('error.code', 'FACE_QUALITY_FAILED');
        $second = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($second, $device))->assertUnprocessable()->assertJsonPath('error.code', 'LIVENESS_FAILED');
        $this->assertDatabaseCount('face_enrollments', 0);
    }

    public function test_registration_requires_consent_and_rejects_client_selected_employee(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        Http::fake();
        $challenge = $this->challenge($device);
        $payload = $this->payload($challenge, $device);
        $this->postJson('/api/v1/face/enrollments', [...$payload, 'consent' => false])->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->postJson('/api/v1/face/enrollments', [...$payload, 'employee_id' => Employee::factory()->create()->id])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        Http::assertNothingSent();
        $this->assertDatabaseCount('face_enrollments', 0);
    }

    public function test_challenge_is_bound_to_device_and_login_token_and_expires(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        Http::fake();
        $challenge = $this->challenge($device);
        $payload = $this->payload($challenge, $device);
        $this->postJson('/api/v1/face/enrollments', [...$payload, 'device_id' => 'another-device'])->assertForbidden();
        $otherToken = $user->createToken('second', ['mobile'])->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($otherToken)->postJson('/api/v1/face/enrollments', $payload)->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($token);
        $this->travel(3)->minutes();
        $this->postJson('/api/v1/face/enrollments', $payload)->assertConflict()->assertJsonPath('error.code', 'ENROLLMENT_CHALLENGE_EXPIRED');
        Http::assertNothingSent();
    }

    public function test_revoked_or_other_employee_device_cannot_create_challenge(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        $this->postJson('/api/v1/face/enrollment-challenges', ['device_id' => 'not-mine'])->assertForbidden();
        $device->update(['active' => false]);
        $this->postJson('/api/v1/face/enrollment-challenges', ['device_id' => $device->device_id])->assertForbidden();
        $this->assertDatabaseCount('face_enrollment_challenges', 0);
    }

    public function test_enrolled_face_cannot_be_overwritten_by_mobile(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        $this->provider();
        $first = $this->challenge($device);
        $second = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($first, $device))->assertOk();
        $this->postJson('/api/v1/face/enrollments', $this->payload($second, $device))->assertConflict()->assertJsonPath('error.code', 'FACE_ALREADY_ENROLLED');
        $this->postJson('/api/v1/face/enrollment-challenges', ['device_id' => $device->device_id])->assertConflict();
        $this->assertDatabaseCount('face_enrollments', 1);
        Http::assertSentCount(1);
    }

    public function test_provider_unavailable_keeps_unenrolled_status_and_blocks_attendance(): void
    {
        [$employee, $user, $token, $device] = $this->client();
        config(['hadir.face_url' => null]);
        Http::fake();
        $this->postJson('/api/v1/face/enrollment-challenges', ['device_id' => $device->device_id])->assertStatus(503)->assertJsonPath('error.code', 'FACE_PROVIDER_UNAVAILABLE');
        $this->getJson('/api/v1/face/enrollments')->assertJsonPath('data.provider_available', false)->assertJsonPath('data.enrolled', false);
        $this->postJson('/api/v1/attendance/challenges', ['device_id' => $device->device_id, 'action' => 'check-in'])->assertForbidden()->assertJsonPath('error.code', 'FACE_ENROLLMENT_REQUIRED');
        $this->postJson('/api/v1/attendance/check-in', ['device_id' => $device->device_id, 'challenge_id' => (string) Str::uuid(), 'latitude' => -7, 'longitude' => 110, 'accuracy_m' => 5, 'captured_at' => now()->toIso8601String(), 'face_capture' => 'sdk-capture'])->assertForbidden()->assertJsonPath('error.code', 'FACE_ENROLLMENT_REQUIRED');
        $this->assertDatabaseCount('attendance_challenges', 0);
        $this->assertDatabaseCount('face_enrollments', 0);
    }

    public function test_admin_details_show_real_status_and_history_without_exposing_capture_or_reference(): void
    {
        [$employee, $user, $token, $device] = $this->client('android');
        $this->provider();
        $challenge = $this->challenge($device);
        $this->postJson('/api/v1/face/enrollments', $this->payload($challenge, $device))->assertOk();
        auth()->forgetGuards();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->getJson('/admin/employees/'.$employee->id.'/face-enrollment')->assertOk()->assertJsonPath('data.enrolled', true)->assertJsonPath('data.registration.platform', 'android')->assertJsonPath('data.history.0.kind', 'enrollment')->assertDontSee('private-provider-reference')->assertDontSee('private-sdk-capture')->assertDontSee('private-server-key')->assertDontSee($challenge['nonce']);
    }

    public function test_admin_details_respect_office_scope_and_employee_cannot_access_admin(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($admin)->getJson('/admin/employees/'.$employee->id.'/face-enrollment')->assertForbidden();
        $this->actingAs(User::findOrFail($employee->user_id))->getJson('/admin/employees/'.$employee->id.'/face-enrollment')->assertForbidden();
    }
}
