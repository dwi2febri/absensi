<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AdminUsernameLoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_admin_logs_in_with_username_and_reaches_dashboard(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'super_admin', 'password' => 'Test-admin-secret-123', 'active' => true]);
        $this->post('/login', ['username' => 'admin', 'password' => 'Test-admin-secret-123'])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($admin);
        $this->get('/admin')->assertOk();
    }

    public function test_email_login_still_works(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'password' => 'Test-admin-secret-123']);
        $this->post('/login', ['email' => $admin->email, 'password' => 'Test-admin-secret-123'])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_wrong_password_and_inactive_admin_are_rejected(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'super_admin', 'password' => 'Test-admin-secret-123', 'active' => true]);
        $this->post('/login', ['username' => 'admin', 'password' => 'wrong'])->assertSessionHasErrors(['username' => 'Username atau kata sandi tidak sesuai.']);
        $this->assertGuest();
        $admin->update(['active' => false]);
        $this->post('/login', ['username' => 'admin', 'password' => 'Test-admin-secret-123'])->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    public function test_employee_cannot_use_username_to_access_admin_dashboard(): void
    {
        User::factory()->create(['username' => 'employee', 'role' => 'pegawai', 'password' => 'Test-employee-secret-123']);
        $this->post('/login', ['username' => 'employee', 'password' => 'Test-employee-secret-123'])->assertForbidden();
        $this->assertGuest();
    }
}
