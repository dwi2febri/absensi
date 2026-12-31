<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\MobileProfile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ApplicationSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_internal_api_new_badge_days_can_be_configured_and_validated_by_global_managers(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $values = ['token_days' => 60, 'theme_colors' => ['#087D81'], 'login_colors' => ['#DFEDF7']];
        $this->assertSame(14, app(ApplicationSettings::class)->values()['internal_api_new_days']);
        foreach ([30, 0, 3650] as $days) {
            $this->actingAs($admin)->put('/admin/settings/application', [...$values, 'internal_api_new_days' => $days])->assertSessionHasNoErrors();
            $this->assertSame($days, app(ApplicationSettings::class)->values()['internal_api_new_days']);
        }
        foreach ([-1, 3651, 1.5, 'invalid', null] as $days) {
            $this->put('/admin/settings/application', [...$values, 'internal_api_new_days' => $days])->assertSessionHasErrors('internal_api_new_days');
            $this->assertSame(3650, app(ApplicationSettings::class)->values()['internal_api_new_days']);
        }
        $this->put('/admin/settings/application', $values)->assertSessionHasNoErrors();
        $this->assertSame(3650, app(ApplicationSettings::class)->values()['internal_api_new_days']);
        $restricted = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($restricted)->put('/admin/settings/application', [...$values, 'internal_api_new_days' => 1])->assertForbidden();
        $this->assertSame(3650, app(ApplicationSettings::class)->values()['internal_api_new_days']);
    }

    public function test_profile_illustration_toggle_is_shared_by_mobile_profiles_and_requires_global_management(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $values = ['token_days' => 60, 'theme_colors' => ['#087D81'], 'login_colors' => ['#DFEDF7']];
        $this->assertTrue(app(MobileProfile::class)->forEmployee($employee, $user)['profile_illustration_enabled']);
        foreach ([false, true, false] as $enabled) {
            $this->actingAs($admin)->put('/admin/settings/application', [...$values, 'profile_illustration_enabled' => $enabled])->assertSessionHasNoErrors();
            $this->assertSame($enabled, app(ApplicationSettings::class)->values()['profile_illustration_enabled']);
            $this->assertSame($enabled, app(MobileProfile::class)->forEmployee($employee, $user)['profile_illustration_enabled']);
        }
        $this->put('/admin/settings/application', [...$values, 'profile_illustration_enabled' => 'invalid'])->assertSessionHasErrors('profile_illustration_enabled');
        $this->assertFalse(app(ApplicationSettings::class)->values()['profile_illustration_enabled']);
        $this->actingAs($user)->put('/admin/settings/application', [...$values, 'profile_illustration_enabled' => true])->assertForbidden();
    }

    public function test_mobile_login_uses_sixty_days_by_default(): void
    {
        $this->travelTo(now()->startOfSecond());
        $employee = Employee::factory()->create();
        User::findOrFail($employee->user_id)->update(['password' => 'password-strong-123']);
        $this->postJson('/api/v1/auth/login', ['login' => $employee->nip, 'password' => 'password-strong-123'])
            ->assertOk()->assertJsonPath('expires_at', now()->addDays(60)->toIso8601String());
    }

    public function test_global_settings_update_active_mobile_sessions_from_the_original_login(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $user = User::factory()->create();
        $active = $user->createToken('Android', ['mobile'], now()->addDays(20))->accessToken;
        $active->forceFill(['created_at' => now()->subDays(10)])->save();
        $expired = $user->createToken('expired', ['mobile'], now()->subDay())->accessToken;
        $other = $user->createToken('integration', ['reports'], now()->addDays(10))->accessToken;
        $values = ['token_days' => 90, 'theme_colors' => ['#123abc', '#765432', '#112233'], 'login_colors' => ['#eeeeee']];
        $this->actingAs($admin)->put('/admin/settings/application', $values)->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $this->assertTrue($active->fresh()->expires_at->equalTo(now()->addDays(80)));
        $this->assertTrue($expired->fresh()->expires_at->equalTo(now()->subDay()));
        $this->assertTrue($other->fresh()->expires_at->equalTo(now()->addDays(10)));
        $this->assertSame(['#123ABC', '#765432', '#112233'], app(ApplicationSettings::class)->values()['theme_colors']);
        $token = app(ApplicationSettings::class)->issueMobileToken($user, 'iOS');
        $this->assertTrue($token->accessToken->expires_at->equalTo(now()->addDays(90)));
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.update', 'user_id' => $admin->id]);
        $this->withoutVite()->get('/admin/settings')->assertInertia(fn (Assert $page) => $page
            ->where('data.applicationSettings.token_days', 90)->where('data.canConfigureApplication', true)
            ->where('applicationAppearance.login_colors', ['#EEEEEE']));
    }

    public function test_scoped_admin_and_monitor_cannot_change_global_settings(): void
    {
        foreach (['admin_sdm', 'admin', 'pegawai'] as $role) {
            $user = User::factory()->create(['role' => $role, 'all_offices' => false]);
            $this->actingAs($user)->put('/admin/settings/application', ApplicationSettings::DEFAULTS)->assertForbidden();
        }
        $this->assertSame(60, app(ApplicationSettings::class)->values()['token_days']);
    }

    public function test_settings_validate_duration_and_one_to_three_hex_colors(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->put('/admin/settings/application', ['token_days' => 0, 'theme_colors' => ['#123456', '#123456', '#123456', '#123456'], 'login_colors' => ['url(evil)']])
            ->assertSessionHasErrors(['token_days', 'theme_colors', 'login_colors.0']);
        $this->assertSame(60, app(ApplicationSettings::class)->values()['token_days']);
    }

    public function test_sidebar_colors_are_saved_shared_and_reset_without_changing_session_duration(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->create(['role' => 'super_admin']);
        $values = [...ApplicationSettings::DEFAULTS, 'token_days' => 90, 'theme_colors' => ['#123456'], 'login_colors' => ['#ABCDEF'], 'sidebar_colors' => ['#123abc', '#274898', '#7856ab']];
        $this->actingAs($admin)->put('/admin/settings/application', $values)->assertSessionHasNoErrors();
        $this->assertSame(['#123ABC', '#274898', '#7856AB'], app(ApplicationSettings::class)->values()['sidebar_colors']);
        $this->withoutVite()->get('/admin/settings')->assertInertia(fn (Assert $page) => $page
            ->where('applicationAppearance.sidebar_colors', ['#123ABC', '#274898', '#7856AB']));
        $token = app(ApplicationSettings::class)->issueMobileToken(User::factory()->create(), 'Android')->accessToken;
        $expires = $token->expires_at->toDateTimeString();
        $this->put('/admin/settings/application', [...ApplicationSettings::DEFAULTS, 'token_days' => 90])->assertSessionHasNoErrors();
        $this->assertSame(['#FFFFFF'], app(ApplicationSettings::class)->values()['sidebar_colors']);
        $this->assertSame(90, app(ApplicationSettings::class)->values()['token_days']);
        $this->assertSame($expires, $token->fresh()->expires_at->toDateTimeString());
    }

    public function test_sidebar_validation_and_older_settings_payloads_preserve_saved_colors(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $values = [...ApplicationSettings::DEFAULTS, 'sidebar_colors' => ['#123456']];
        $this->actingAs($admin)->put('/admin/settings/application', $values)->assertSessionHasNoErrors();
        unset($values['sidebar_colors']);
        $this->put('/admin/settings/application', $values)->assertSessionHasNoErrors();
        $this->assertSame(['#123456'], app(ApplicationSettings::class)->values()['sidebar_colors']);
        $this->put('/admin/settings/application', [...$values, 'sidebar_colors' => ['#111111', '#222222', '#333333', '#444444']])
            ->assertSessionHasErrors('sidebar_colors');
        $this->put('/admin/settings/application', [...$values, 'sidebar_colors' => ['url(evil)']])
            ->assertSessionHasErrors('sidebar_colors.0');
        $this->assertSame(['#123456'], app(ApplicationSettings::class)->values()['sidebar_colors']);
    }

    public function test_public_login_receives_only_appearance_settings(): void
    {
        $this->withoutVite()->get('/login')->assertInertia(fn (Assert $page) => $page
            ->component('Login')->where('applicationAppearance.theme_colors', ['#087D81'])
            ->missing('applicationAppearance.token_days'));
    }

    public function test_public_support_contacts_reflect_saved_and_removed_whatsapp_numbers(): void
    {
        $contactsUrl = '/api/v1/support/contacts';
        $this->getJson($contactsUrl)->assertOk()->assertExactJson(['data' => []]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $settingsUrl = '/admin/settings/application';
        $contacts = [
            ['name' => 'Admin SDM', 'phone' => '0812-3456-7890'],
            ['name' => 'Helpdesk TI', 'phone' => '+62 811 2233 4455'],
        ];
        $this->actingAs($admin)->put($settingsUrl, [...ApplicationSettings::DEFAULTS, 'support_contacts' => $contacts])
            ->assertSessionHasNoErrors();
        $this->getJson($contactsUrl)->assertExactJson(['data' => [
            ['name' => 'Admin SDM', 'phone' => '6281234567890'],
            ['name' => 'Helpdesk TI', 'phone' => '6281122334455'],
        ]]);
        $this->put($settingsUrl, [...ApplicationSettings::DEFAULTS, 'support_contacts' => [
            $contacts[0], ['name' => 'Kontak duplikat', 'phone' => '+6281234567890'],
        ]])->assertSessionHasErrors('support_contacts.1.phone');
        $this->put($settingsUrl, ApplicationSettings::DEFAULTS)->assertSessionHasNoErrors();
        $this->getJson($contactsUrl)->assertExactJson(['data' => []]);
    }
}
