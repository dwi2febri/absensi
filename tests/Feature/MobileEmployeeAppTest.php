<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\EmployeeAccountService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobileEmployeeAppTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_employee_id_credentials_are_hashed_and_existing_password_is_preserved(): void
    {
        $employee = Employee::factory()->create(['nip' => '001-042', 'user_id' => null]);
        $service = app(EmployeeAccountService::class);
        $this->assertTrue($service->provision($employee));
        $user = User::findOrFail($employee->fresh()->user_id);
        $this->assertNotSame('001-042', $user->password);
        $this->assertTrue(Hash::check('001-042', $user->password));
        $this->postJson('/api/v1/auth/login', ['login' => '001-042', 'password' => '001-042'])->assertOk()->assertJsonPath('initial_password', true)->assertJsonStructure(['token', 'onboarding']);
        $user->update(['password' => 'Changed-secret-123']);
        $this->assertFalse($service->provision($employee->fresh()));
        $this->assertTrue(Hash::check('Changed-secret-123', $user->fresh()->password));
    }

    public function test_wrong_password_and_inactive_employee_cannot_login(): void
    {
        $employee = Employee::factory()->create(['nip' => '123-004', 'user_id' => null]);
        app(EmployeeAccountService::class)->provision($employee);
        $this->postJson('/api/v1/auth/login', ['login' => '123-004', 'password' => 'wrong'])->assertUnauthorized();
        $employee->update(['active' => false]);
        $this->postJson('/api/v1/auth/login', ['login' => '123-004', 'password' => '123-004'])->assertForbidden();
    }

    public function test_mobile_login_registers_the_device_and_returns_the_profile_in_one_response(): void
    {
        $employee = Employee::factory()->create(['nip' => '001-042', 'user_id' => null]);
        app(EmployeeAccountService::class)->provision($employee);
        $payload = ['login' => '001-042', 'password' => '001-042',
            'device' => ['device_id' => 'phone-one', 'name' => 'Android', 'platform' => 'android']];
        $response = $this->postJson('/api/v1/auth/login', $payload)->assertOk()
            ->assertJsonPath('profile.data.id', $employee->id)
            ->assertJsonPath('profile.office.id', $employee->office_id)
            ->assertJsonPath('profile.onboarding.requires_registration', true)
            ->assertJsonMissingPath('profile.data.password')
            ->assertJsonStructure(['token', 'onboarding', 'profile' => ['server_time']]);
        $this->assertDatabaseHas('employee_devices', ['employee_id' => $employee->id, 'device_id' => 'phone-one', 'active' => true]);
        $this->withToken($response->json('token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $employee->id);

        DB::table('employee_devices')->where('employee_id', $employee->id)->where('device_id', 'phone-one')->update(['active' => false]);
        $this->postJson('/api/v1/auth/login', $payload)->assertForbidden()->assertJsonMissingPath('token');
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseCount('employee_devices', 1);
    }

    public function test_admin_device_management_enforces_office_scope_and_allows_registration_after_reset(): void
    {
        $employee = Employee::factory()->create(['nip' => '001-042', 'user_id' => null]);
        app(EmployeeAccountService::class)->provision($employee);
        $deviceData = ['device_id' => 'revoked-web', 'name' => 'Web', 'platform' => 'web'];
        $device = EmployeeDevice::create(['employee_id' => $employee->id, ...$deviceData, 'active' => false]);
        $otherDevice = EmployeeDevice::create(['employee_id' => $employee->id, ...$deviceData, 'device_id' => 'other-web', 'active' => false]);
        $url = route('employees.devices.index', $employee);
        $deviceUrl = route('employees.devices.update', [$employee, $device]);
        $credentials = ['login' => $employee->nip, 'password' => $employee->nip, 'device' => $deviceData];
        $otherEmployee = Employee::factory()->create();
        $unrelatedDevice = EmployeeDevice::create(['employee_id' => $otherEmployee->id, ...$deviceData, 'active' => false]);

        $this->postJson('/api/v1/auth/login', $credentials)->assertForbidden();
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'all_offices' => true]))->getJson($url)->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($admin)->patchJson($deviceUrl, ['active' => true])->assertForbidden();
        $this->deleteJson($url, ['confirmed' => true])->assertForbidden();
        $this->assertFalse($device->fresh()->active);

        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson(route('employees.devices.update', [$employee, $unrelatedDevice]), ['active' => true])->assertNotFound();
        $this->patchJson($deviceUrl, [])->assertUnprocessable();
        $this->patchJson($deviceUrl, ['active' => true])->assertOk();
        $this->patchJson($deviceUrl, ['active' => true])->assertOk();
        $this->assertTrue($device->fresh()->active);
        $this->assertFalse($otherDevice->fresh()->active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee_device.status_update', 'subject' => (string) $device->id, 'user_id' => $admin->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'employee_device.status_update')->count());
        $this->postJson('/api/v1/auth/login', $credentials)->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->patchJson($deviceUrl, ['active' => false])->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/auth/login', $credentials)->assertForbidden();

        $this->deleteJson($url)->assertUnprocessable();
        $this->deleteJson($url, ['confirmed' => true])->assertOk()->assertExactJson(['data' => []]);
        $this->assertDatabaseMissing('employee_devices', ['employee_id' => $employee->id]);
        $this->assertFalse($unrelatedDevice->fresh()->active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee_device.reset', 'subject' => (string) $employee->id, 'user_id' => $admin->id]);
        $this->postJson('/api/v1/auth/login', $credentials)->assertOk();
        $this->assertDatabaseHas('employee_devices', ['employee_id' => $employee->id, 'device_id' => 'revoked-web', 'active' => true]);
    }

    public function test_password_change_checks_current_password_and_revokes_other_sessions(): void
    {
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $user->update(['password' => 'Old-password-123']);
        $token = $user->createToken('current')->plainTextToken;
        $user->createToken('other');
        $this->withToken($token)->putJson('/api/v1/me/password', ['current_password' => 'wrong', 'password' => 'New-password-123', 'password_confirmation' => 'New-password-123'])->assertUnprocessable();
        $this->withToken($token)->putJson('/api/v1/me/password', ['current_password' => 'Old-password-123', 'password' => 'New-password-123', 'password_confirmation' => 'New-password-123'])->assertNoContent();
        $this->assertTrue(Hash::check('New-password-123', $user->fresh()->password));
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'event_type' => 'security.password_changed']);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertFalse($user->fresh()->initial_password);
    }

    public function test_private_documents_and_payslips_are_isolated_by_employee(): void
    {
        Storage::fake('local');
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create(['office_id' => $employee->office_id]);
        Storage::disk('local')->put('private.pdf', 'secret');
        $document = Document::create(['title' => 'Personal', 'path' => 'private.pdf', 'original_name' => 'private.pdf', 'office_id' => null, 'employee_id' => $other->id, 'uploaded_by' => $other->user_id]);
        $id = DB::table('payslips')->insertGetId(['employee_id' => $other->id, 'period' => '2026-11', 'earnings' => '[]', 'deductions' => '[]', 'gross_pay' => 10, 'deduction_total' => 0, 'net_pay' => 10, 'published_at' => now()]);
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/documents')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->get('/api/v1/documents/'.$document->id.'/download')->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/payslips')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->get('/api/v1/payslips/'.$id.'/download')->assertNotFound();
    }

    public function test_admin_deletes_documents_and_announcements_from_employee_lists_and_removes_the_document_file(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $document = Document::create(['title' => 'Panduan', 'path' => 'documents/guide.pdf', 'original_name' => 'guide.pdf', 'uploaded_by' => $admin->id]);
        $disk->put($document->path, 'Guide');
        $announcement = Announcement::create(['title' => 'Rapat', 'body' => 'Jadwal rapat.', 'created_by' => $admin->id]);
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/documents')->assertOk()->assertJsonPath('data.0.id', $document->id);
        $this->getJson('/api/v1/announcements')->assertOk()->assertJsonPath('data.0.id', $announcement->id);

        auth()->forgetGuards();
        $this->withHeader('Authorization', '')->actingAs($admin)->from('/admin/documents');
        $this->delete(route('documents.destroy', $document))->assertRedirect('/admin/documents')->assertSessionHasNoErrors();
        $this->delete(route('announcements.destroy', $announcement))->assertRedirect('/admin/documents')->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        $this->assertModelMissing($announcement);
        $disk->assertMissing($document->path);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'document.delete', 'subject' => (string) $document->id]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'announcement.delete', 'subject' => (string) $announcement->id]);

        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/documents')->assertOk()->assertJsonCount(0, 'data');
        $this->get('/api/v1/documents/'.$document->id.'/download')->assertNotFound();
        $this->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_scoped_admin_cannot_delete_company_wide_or_out_of_scope_content(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $employee = Employee::factory()->create();
        $outside = Employee::factory()->create();
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $this->actingAs($admin)->from('/admin/documents');

        foreach ([null, $outside->office_id, $employee->office_id] as $officeId) {
            $path = 'documents/guide-'.($officeId ?? 'all').'.pdf';
            $disk->put($path, 'Guide');
            $document = Document::create(['title' => 'Panduan', 'path' => $path, 'original_name' => 'guide.pdf', 'office_id' => $officeId, 'uploaded_by' => $admin->id]);
            $announcement = Announcement::create(['title' => 'Rapat', 'body' => 'Jadwal rapat.', 'office_id' => $officeId, 'created_by' => $admin->id]);
            $deleteDocument = $this->delete(route('documents.destroy', $document));
            $deleteAnnouncement = $this->delete(route('announcements.destroy', $announcement));
            if ($officeId === $employee->office_id) {
                $deleteDocument->assertRedirect('/admin/documents');
                $deleteAnnouncement->assertRedirect('/admin/documents');
                $this->assertModelMissing($document);
                $this->assertModelMissing($announcement);
                $disk->assertMissing($path);
            } else {
                $deleteDocument->assertForbidden();
                $deleteAnnouncement->assertForbidden();
                $this->assertModelExists($document);
                $this->assertModelExists($announcement);
                $disk->assertExists($path);
            }
        }
    }

    public function test_mobile_profile_exposes_office_and_coworkers_only_from_current_office(): void
    {
        $employee = Employee::factory()->create();
        $coworker = Employee::factory()->create(['office_id' => $employee->office_id]);
        Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('office.id', $employee->office_id)->assertJsonMissingPath('data.password');
        $this->withToken($token)->getJson('/api/v1/requests/options')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $coworker->id);
    }

    public function test_hourly_permission_is_calculated_by_server_and_attachment_stays_private(): void
    {
        Storage::fake('local');
        User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $payload = ['type' => 'izin', 'start_date' => today()->toDateString(), 'end_date' => today()->toDateString(), 'reason' => 'Keperluan keluarga', 'details' => ['duration_mode' => 'hours', 'start_time' => '10:00', 'end_time' => '12:00', 'duration_minutes' => 9999], 'attachment' => UploadedFile::fake()->create('surat.pdf', 20, 'application/pdf')];
        $response = $this->withToken($token)->withHeader('Idempotency-Key', 'hourly-permission')->postJson('/api/v1/requests', $payload)->assertOk()->assertJsonPath('data.details.duration_minutes', 120)->assertJsonPath('data.attachment_name', 'surat.pdf')->assertJsonMissingPath('data.attachment_path');
        $id = $response->json('data.id');
        $this->withToken($token)->get('/api/v1/requests/'.$id.'/attachment')->assertOk();
        $other = Employee::factory()->create();
        $otherToken = User::findOrFail($other->user_id)->createToken('other')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->get('/api/v1/requests/'.$id.'/attachment')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->withHeader('Idempotency-Key', 'hourly-permission')->postJson('/api/v1/requests', [...$payload, 'attachment' => UploadedFile::fake()->createWithContent('surat.pdf', "%PDF-1.4\nDifferent attachment content")])->assertConflict();
    }

    public function test_scoped_admin_can_send_private_documents_only_to_employees_in_scope(): void
    {
        Storage::fake('local');
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $employee->office_id]);
        $this->actingAs($admin)->post('/admin/documents', ['title' => 'Surat penugasan', 'employee_id' => $employee->id, 'file' => UploadedFile::fake()->create('surat.pdf', 20, 'application/pdf')])->assertRedirect();
        $this->assertDatabaseHas('documents', ['employee_id' => $employee->id, 'office_id' => $employee->office_id]);
        $this->actingAs($admin)->post('/admin/documents', ['title' => 'Dilarang', 'employee_id' => $other->id, 'file' => UploadedFile::fake()->create('surat.pdf', 20, 'application/pdf')])->assertNotFound();
        $this->assertDatabaseCount('documents', 1);
    }

    public function test_sick_leave_and_claims_require_supporting_attachments(): void
    {
        $employee = Employee::factory()->create();
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        foreach (['sakit', 'klaim'] as $type) {
            $this->withToken($token)->withHeader('Idempotency-Key', 'missing-'.$type)->postJson('/api/v1/requests', ['type' => $type, 'start_date' => today()->toDateString(), 'end_date' => today()->toDateString(), 'reason' => 'Keterangan', 'amount' => 150000])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        }
        $this->assertDatabaseCount('employee_requests', 0);
    }
}
