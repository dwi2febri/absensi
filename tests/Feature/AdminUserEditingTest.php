<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Access;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserEditingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_super_admin_can_edit_account_identity_without_changing_password_or_permissions(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $monitor = User::factory()->create(['role' => 'admin', 'username' => 'monitor', 'all_offices' => false]);
        $hash = $monitor->password;
        $payload = ['name' => 'Nama baru', 'username' => 'monitor-baru', 'email' => 'new@example.test'];
        $url = '/admin/users/'.$monitor->id;
        $this->actingAs($admin)->put($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', [...$payload, 'id' => $monitor->id, 'role' => 'admin', 'password' => $hash, 'all_offices' => false]);
        $this->put($url, $payload)->assertSessionHasNoErrors();
        $this->put($url, [...$payload, 'role' => 'super_admin'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.update', 'subject' => (string) $monitor->id]);
    }

    public function test_password_change_revokes_old_sessions_and_tokens_and_does_not_log_the_secret(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $monitor = User::factory()->create(['role' => 'admin']);
        $monitor->createToken('old-session');
        DB::table('sessions')->insert(['id' => 'old-web-session', 'user_id' => $monitor->id, 'payload' => '', 'last_activity' => time()]);
        $password = 'new-password-12345';
        $this->actingAs($admin)->put('/admin/users/'.$monitor->id.'/password', ['password' => $password, 'password_confirmation' => $password])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($password, $monitor->fresh()->password));
        $this->assertNull($monitor->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-web-session']);
        $this->assertSame(0, $monitor->tokens()->count());
        $audit = DB::table('audit_logs')->where('action', 'user.password_update')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($password, $audit->changes);
    }

    public function test_only_super_admin_can_switch_admin_roles_without_expanding_office_scope(): void
    {
        $super = User::factory()->create(['role' => 'super_admin']);
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $monitor = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        $payload = ['name' => $monitor->name, 'username' => 'monitor-lokal', 'email' => $monitor->email];
        $url = '/admin/users/'.$monitor->id;

        $this->actingAs($admin)->put($url, [...$payload, 'role' => 'admin_sdm'])->assertForbidden();
        $this->assertSame('admin', $monitor->fresh()->role);

        $this->actingAs($super)->put($url, [...$payload, 'role' => 'admin_sdm'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $monitor->id, 'role' => 'admin_sdm', 'all_offices' => false]);

        $this->put($url, [...$payload, 'role' => 'admin'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $monitor->id, 'role' => 'admin', 'all_offices' => false]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.update', 'subject' => (string) $monitor->id, 'user_id' => $super->id]);

        $this->put('/admin/users/'.$super->id, ['role' => 'admin'])->assertForbidden();
        $this->assertSame('super_admin', $super->fresh()->role);
    }

    public function test_own_password_change_requires_current_password_and_matching_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'password' => 'old-password-123']);
        $url = '/admin/users/'.$admin->id.'/password';
        $payload = ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
        $this->actingAs($admin)->put($url, $payload)->assertSessionHasErrors('current_password');
        $this->put($url, [...$payload, 'current_password' => 'wrong-password'])->assertSessionHasErrors('current_password');
        $this->put($url, [...$payload, 'current_password' => 'old-password-123', 'password_confirmation' => 'different-password'])->assertSessionHasErrors('password');
        $this->put($url, [...$payload, 'current_password' => 'old-password-123'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check($payload['password'], $admin->fresh()->password));
    }

    public function test_scoped_admin_can_edit_created_monitors_but_not_other_managers_or_monitors(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $ownMonitor = User::factory()->create(['role' => 'admin']);
        $otherMonitor = User::factory()->create(['role' => 'admin']);
        $super = User::factory()->create(['role' => 'super_admin']);
        Access::audit($admin, 'user.create', (string) $ownMonitor->id);
        $password = ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
        $this->actingAs($admin)->put('/admin/users/'.$ownMonitor->id.'/password', $password)->assertSessionHasNoErrors();
        foreach ([$otherMonitor, $super] as $target) {
            $this->put('/admin/users/'.$target->id.'/password', $password)->assertForbidden();
            $this->put('/admin/users/'.$target->id, ['name' => 'Changed', 'username' => 'changed', 'email' => 'changed@example.test'])->assertForbidden();
        }
        $this->actingAs($ownMonitor)->put('/admin/users/'.$admin->id.'/password', $password)->assertForbidden();
    }

    public function test_duplicate_username_and_email_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'username' => 'existing']);
        $monitor = User::factory()->create(['role' => 'admin', 'username' => 'monitor']);
        $this->actingAs($admin)->put('/admin/users/'.$monitor->id, ['name' => 'Changed', 'username' => $admin->username, 'email' => $admin->email])
            ->assertSessionHasErrors(['username', 'email']);
        $this->assertSame('monitor', $monitor->fresh()->username);
    }
}
