<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\FaceEnrollmentService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeAccountResetTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_face_reset_removes_only_registration_and_invalidates_pending_challenges(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile', ['mobile']);
        $path = 'face-registrations/employee.enc';
        Storage::disk('local')->put($path, Crypt::encryptString('private-face-photo'));
        DB::table('face_registration_photos')->insert(['employee_id' => $employee->id, 'encrypted_path' => $path, 'device_id' => 'phone', 'platform' => 'android', 'consent_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$employee, $other] as $item) {
            DB::table('face_enrollments')->insert(['employee_id' => $item->id, 'provider_reference' => 'reference-'.$item->id, 'enrolled_by' => $item->user_id, 'source' => 'mobile', 'created_at' => now(), 'updated_at' => now()]);
        }
        $challenge = ['id' => (string) Str::uuid(), 'employee_id' => $employee->id, 'token_id' => $token->accessToken->id, 'device_id' => 'phone', 'nonce' => Str::random(64), 'expires_at' => now()->addMinutes(2), 'created_at' => now(), 'updated_at' => now()];
        DB::table('face_enrollment_challenges')->insert($challenge);
        DB::table('attendance_challenges')->insert([...$challenge, 'action' => 'check-in']);
        DB::table('face_verification_attempts')->insert(['employee_id' => $employee->id, 'challenge_id' => $challenge['id'], 'outcome' => 'passed', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->delete('/admin/employees/'.$employee->id.'/face-enrollment', ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('face_registration_photos', ['employee_id' => $employee->id]);
        $this->assertDatabaseMissing('face_enrollments', ['employee_id' => $employee->id]);
        $this->assertDatabaseHas('face_enrollments', ['employee_id' => $other->id]);
        Storage::disk('local')->assertMissing($path);
        $this->assertNotNull(DB::table('attendance_challenges')->find($challenge['id'])->used_at);
        $this->assertDatabaseHas('face_enrollment_challenges', ['id' => $challenge['id'], 'outcome' => 'FACE_RESET']);
        $this->assertDatabaseHas('face_verification_attempts', ['employee_id' => $employee->id, 'outcome' => 'passed']);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'face.reset', 'subject' => (string) $employee->id]);
        $status = app(FaceEnrollmentService::class)->status($employee);
        $this->assertTrue($status['requires_registration']);
        $this->assertFalse($status['registration_complete']);
        Auth::forgetGuards();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertOk()->assertJsonPath('onboarding.requires_registration', true);
    }

    public function test_password_reset_restores_employee_id_and_revokes_old_sessions(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $user = User::factory()->create(['password' => 'changed-password-123']);
        $user->forceFill(['initial_password' => false])->save();
        $employee = Employee::factory()->create(['user_id' => $user->id, 'nip' => '102-120']);
        $token = $user->createToken('Android', ['mobile'])->plainTextToken;
        $other = User::factory()->create();
        $otherToken = $other->createToken('iOS', ['mobile'])->accessToken;
        $this->actingAs($admin)->post('/admin/employees/'.$employee->id.'/reset-password', ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('102-120', $user->fresh()->password));
        $this->assertTrue($user->fresh()->initial_password);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.password_reset', 'subject' => (string) $employee->id]);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['login' => '102-120', 'password' => 'changed-password-123'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['login' => '102-120', 'password' => '102-120'])->assertOk()->assertJsonPath('initial_password', true);
        $changes = DB::table('audit_logs')->where('action', 'employee.password_reset')->value('changes');
        $this->assertStringNotContainsString('password', $changes);
        $this->assertStringNotContainsString('102-120', $changes);
    }

    public function test_both_resets_require_confirmation_and_respect_admin_office_scope(): void
    {
        $employee = Employee::factory()->create();
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        foreach (['face', 'password'] as $action) {
            $path = '/admin/employees/'.$employee->id.($action === 'face' ? '/face-enrollment' : '/reset-password');
            $method = $action === 'face' ? 'delete' : 'post';
            $this->actingAs($scoped)->{$method}($path, ['confirmed' => true])->assertForbidden();
            $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => true]);
            $this->actingAs($monitor)->{$method}($path, ['confirmed' => true])->assertForbidden();
            DB::table('user_offices')->insertOrIgnore(['user_id' => $scoped->id, 'office_id' => $employee->office_id]);
            $this->actingAs($scoped)->{$method}($path, [])->assertSessionHasErrors('confirmed');
            DB::table('user_offices')->where('user_id', $scoped->id)->delete();
        }
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_sso_reset_uses_simpeg_id_and_returns_the_temporary_password_without_storing_it(): void
    {
        config(['services.employee_sso' => ['enabled' => true, 'url' => 'https://sso.test', 'app' => 'ruang_hadir', 'token' => 'test-app-token']]);
        Http::preventStrayRequests();
        Http::fake(['https://sso.test/api/auth/admin-reset-password' => Http::response([
            'status' => 200, 'data' => ['temporary_password' => '010293'],
        ])]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['simpeg_id' => 'api:EMP-112', 'nip' => 'EMP-112']);
        $user = User::findOrFail($employee->user_id);
        $originalHash = $user->password;
        $token = $user->createToken('Android', ['mobile'])->accessToken;
        $url = route('employees.password.reset', $employee);
        $this->actingAs($admin)->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
        Http::assertNothingSent();

        $this->postJson($url, ['confirmed' => true])->assertOk()
            ->assertJsonPath('temporary_password', '010293')
            ->assertHeader('Cache-Control', 'no-store, private');
        Http::assertSent(fn ($request) => $request->url() === 'https://sso.test/api/auth/admin-reset-password'
            && $request->hasHeader('App', 'ruang_hadir')
            && $request->hasHeader('X-App-Token', 'test-app-token')
            && $request->data() === ['id_peg' => 'EMP-112']);
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $audit = DB::table('audit_logs')->where('action', 'employee.password_reset')->where('subject', (string) $employee->id)->sole();
        $this->assertSame(['provider' => 'sso'], json_decode($audit->changes, true));
        $this->assertStringNotContainsString('010293', serialize(session()->all()));
    }

    public function test_sso_reset_failure_keeps_the_local_session_and_requires_office_access(): void
    {
        config(['services.employee_sso' => ['enabled' => true, 'url' => 'https://sso.test', 'app' => 'ruang_hadir', 'token' => 'test-app-token']]);
        Http::preventStrayRequests();
        Http::fake(['https://sso.test/api/auth/admin-reset-password' => Http::response(['status' => 404], 404)]);
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('Android', ['mobile'])->accessToken;
        $url = route('employees.password.reset', $employee);
        $scopedAdmin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scopedAdmin)->postJson($url, ['confirmed' => true])->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->postJson($url, ['confirmed' => true])->assertConflict()->assertJsonPath('error.code', 'SSO_RESET_REJECTED');
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_employee_password_reset_never_changes_an_admin_account(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create(['user_id' => $admin->id]);
        $password = $admin->password;
        $this->actingAs($admin)->post('/admin/employees/'.$employee->id.'/reset-password', ['confirmed' => true])->assertSessionHasErrors('employee');
        $this->assertSame($password, $admin->fresh()->password);
    }
}
