<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminSessionExpiryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    public function test_login_page_is_not_cached_and_issues_the_current_csrf_cookie(): void
    {
        $this->get('/login')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertCookie('XSRF-TOKEN')->assertDontSee('name="csrf-token"', false);
    }

    public function test_stale_login_token_forces_a_full_page_refresh_without_authenticating(): void
    {
        User::factory()->create(['username' => 'admin', 'role' => 'super_admin', 'password' => 'Test-admin-secret-123']);
        $this->withSession(['_token' => 'current-token'])
            ->withHeaders(['X-Inertia' => 'true', 'Accept' => 'text/html', 'X-CSRF-TOKEN' => 'old-token'])
            ->post('/login', ['username' => 'admin', 'password' => 'Test-admin-secret-123'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('login'))
            ->assertSessionHas('warning')->assertSessionMissing('_old_input.password');

        $this->assertGuest();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.login']);
    }

    public function test_login_succeeds_after_the_page_refresh_provides_a_new_token(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'super_admin', 'password' => 'Test-admin-secret-123']);
        $this->withSession(['_token' => 'current-token'])->withHeader('X-CSRF-TOKEN', 'old-token')
            ->post('/login', ['username' => 'admin', 'password' => 'Test-admin-secret-123'])->assertRedirect('/login')->assertStatus(303);
        $this->get('/login?refresh=1')->assertOk()->assertCookie('XSRF-TOKEN')
            ->assertInertia(fn (Assert $page) => $page->component('Login')->where('sessionNotice', 'Halaman login telah diperbarui. Silakan masuk kembali.'));
        $token = $this->app['session.store']->token();

        $this->withHeader('X-CSRF-TOKEN', $token)->post('/login', ['username' => 'admin', 'password' => 'Test-admin-secret-123'])
            ->assertRedirect('/admin')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_expired_admin_session_does_not_apply_a_stale_form_submission(): void
    {
        $this->withSession(['_token' => 'current-token'])
            ->withHeaders(['X-Inertia' => 'true', 'Accept' => 'text/html', 'X-CSRF-TOKEN' => 'old-token'])
            ->put('/admin/settings/application', ['token_days' => 365])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('application_settings', ['key' => 'token_days']);
    }

    public function test_authenticated_user_with_stale_csrf_keeps_their_session_and_reloads_dashboard(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->withSession(['_token' => 'current-token'])
            ->withHeaders(['X-Inertia' => 'true', 'Accept' => 'text/html', 'X-CSRF-TOKEN' => 'old-token'])
            ->put('/admin/settings/application', ['token_days' => 365])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('dashboard'));

        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseMissing('application_settings', ['key' => 'token_days']);
    }

    public function test_json_requests_keep_their_csrf_error_instead_of_redirecting(): void
    {
        $this->withSession(['_token' => 'current-token'])->withHeader('X-CSRF-TOKEN', 'old-token')
            ->postJson('/login', ['username' => 'admin', 'password' => 'unused'])
            ->assertStatus(419)->assertJsonStructure(['message']);

        $this->assertGuest();
    }
}
