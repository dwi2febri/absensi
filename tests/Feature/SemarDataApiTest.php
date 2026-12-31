<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\AttendanceBreakdown;
use App\Services\InternalApiDocumentation;
use App\Services\ReportService;
use App\Services\SemarDataApi;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SemarDataApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00', 'Asia/Jakarta'));
    }

    private function token(User $user, array $abilities = [SemarDataApi::ABILITY]): string
    {
        return $user->createToken(SemarDataApi::TOKEN_PREFIX.'Uji integrasi', $abilities, now()->addDays(30))->plainTextToken;
    }

    private function regularSchedule(User $admin): void
    {
        app(WorkCalendarService::class)->activate($admin, Shift::create(['name' => 'Reguler', 'start_time' => '07:45', 'end_time' => '16:00', 'grace_minutes' => 0, 'weekdays' => [1, 2, 3, 4, 5]]));
    }

    public function test_admin_documentation_exposes_contract_and_owned_token_metadata_without_secrets(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $mine = $this->token($admin);
        $other = User::factory()->create(['role' => 'admin_sdm']);
        $this->token($other);
        $this->actingAs($admin)->get('/admin/api-docs')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('page', 'api-docs')->where('data.endpoint', route('api.attendance-breakdown'))
            ->has('data.dashboardEndpoints', 4)->where('data.dashboardEndpoints.0.endpoint', route('api.dashboard.section', ['section' => 'attendance-composition']))->where('data.dashboard.endpoint', route('api.dashboard'))->where('data.cutoffDay', 20)->where('data.canManageTokens', true)->has('data.tokens', 1)
            ->missing('data.tokens.0.token')->missing('data.tokens.0.abilities'));
        $this->assertNotContains($mine, session()->all());
        $this->actingAs(User::factory()->create(['role' => 'pegawai']))->get('/admin/api-docs')->assertForbidden();
        $monitor = User::factory()->create(['role' => 'admin']);
        $this->actingAs($monitor)->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page->where('data.canManageTokens', false)->has('data.tokens', 0));
    }

    public function test_internal_documentation_covers_active_mobile_methods_and_preserves_authentication_contract(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);

        $response = $this->actingAs($admin)->get('/admin/api-docs');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('data.internalApi.endpoints')
            ->has('data.internalApi.schemas.Login'));
        $catalog = collect($response->original->getData()['page']['props']['data']['internalApi']['endpoints']);
        $this->assertSame($catalog->count(), $catalog->pluck('id')->unique()->count());
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || str_starts_with($route->uri(), 'api/v1/reports/')) {
                continue;
            }
            $paths = $route->uri() === 'api/v1/attendance/{action}' ? ['api/v1/attendance/check-in', 'api/v1/attendance/check-out'] : [$route->uri()];
            foreach ($paths as $path) {
                foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                    $entry = $catalog->first(fn (array $endpoint): bool => $endpoint['path'] === '/'.$path && $endpoint['method'] === $method);
                    $this->assertNotNull($entry, $method.' '.$path.' missing from internal documentation');
                    $this->assertSame(in_array('auth:sanctum', $route->gatherMiddleware(), true), $entry['authenticated']);
                    $this->assertNotEmpty($entry['responses']);
                }
            }
        }
        $login = $catalog->firstWhere('id', 'POST /auth/login');
        $this->assertStringContainsString('SSO', $login['description']);
        $this->assertArrayNotHasKey('Authorization', $login['headers']);
        $this->assertArrayHasKey('device', $login['requestBody']['content']['application/json']['schema']['properties']);
        $agenda = $catalog->firstWhere('id', 'DELETE /calendar/agenda/{entry}');
        $this->assertArrayHasKey('204', $agenda['responses']);
        $this->assertSame('Bearer TOKEN_LOGIN_PEGAWAI', $agenda['headers']['Authorization']);
        $this->assertNull($agenda['requestBody']);
        $checkIn = $catalog->firstWhere('id', 'POST /attendance/check-in');
        $this->assertArrayHasKey('Idempotency-Key', $checkIn['headers']);
        $this->assertArrayHasKey('requestBody', $checkIn);
    }

    public function test_new_internal_endpoint_badge_expires_without_resetting_its_first_seen_date(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page
            ->where('data.internalApi.newDays', 14)
            ->where('data.internalApi.endpoints', fn ($items): bool => collect($items)->filter(fn ($item): bool => in_array($item['id'], config('internal-api.existing_endpoints'), true))->every(fn ($item): bool => ! $item['is_new'])));
        Route::get('api/v1/testing/new-feature', fn (): array => [])->middleware('auth:sanctum');

        $read = fn () => $this->get('/admin/api-docs')->assertOk()->original->getData()['page']['props']['data']['internalApi']['endpoints'];
        $entry = collect($read())->firstWhere('id', 'GET /testing/new-feature');
        $this->assertTrue($entry['is_new']);
        $this->assertSame('GET /testing/new-feature', $entry['summary']);
        $introduced = $entry['introduced_at'];
        $this->travelTo(CarbonImmutable::parse($introduced)->addDays(14)->subSecond());
        $entry = collect($read())->firstWhere('id', 'GET /testing/new-feature');
        $this->assertTrue($entry['is_new']);
        $this->assertSame($introduced, $entry['introduced_at']);
        $this->travelTo(CarbonImmutable::parse($introduced)->addDays(14));
        $entry = collect($read())->firstWhere('id', 'GET /testing/new-feature');
        $this->assertFalse($entry['is_new']);
        $this->assertSame($introduced, $entry['introduced_at']);

        app(ApplicationSettings::class)->save($admin, ['internal_api_new_days' => 30]);
        $this->assertTrue(collect($read())->firstWhere('id', 'GET /testing/new-feature')['is_new']);
        app(ApplicationSettings::class)->save($admin, ['internal_api_new_days' => 0]);
        $entry = collect($read())->firstWhere('id', 'GET /testing/new-feature');
        $this->assertFalse($entry['is_new']);
        $this->assertNull($entry['new_until']);
        $this->assertSame($introduced, $entry['introduced_at']);
    }

    public function test_internal_endpoint_registry_tracks_each_method_and_retains_dates_after_route_reappears(): void
    {
        $documentation = app(InternalApiDocumentation::class);
        Route::match(['GET', 'POST'], 'api/v1/testing/multi-method', fn (): array => []);

        $items = collect($documentation->documentation()['endpoints']);

        $this->assertTrue($items->firstWhere('id', 'GET /testing/multi-method')['is_new']);
        $this->assertTrue($items->firstWhere('id', 'POST /testing/multi-method')['is_new']);
        $introduced = $items->firstWhere('id', 'POST /testing/multi-method')['introduced_at'];
        $stored = DB::table('application_settings')->where('key', 'internal_api_endpoint_dates')->value('value');
        $this->travelTo(CarbonImmutable::parse($introduced)->addDays(20));
        $this->assertFalse(collect($documentation->documentation()['endpoints'])->firstWhere('id', 'POST /testing/multi-method')['is_new']);
        $this->assertSame($stored, DB::table('application_settings')->where('key', 'internal_api_endpoint_dates')->value('value'));
    }

    public function test_admin_can_issue_read_only_expiring_token_and_revoke_only_their_own_token(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $response = $this->actingAs($admin)->postJson('/admin/api-docs/tokens', ['name' => 'Dashboard', 'expires_days' => 7])->assertCreated();
        $id = $response->json('data.id');
        $plain = $response->json('data.token');
        $record = $admin->tokens()->findOrFail($id);
        $this->assertSame([SemarDataApi::ABILITY, SemarDataApi::DASHBOARD_ABILITY], $record->abilities);
        $this->assertTrue($record->expires_at->equalTo(now()->addDays(7)));
        $this->assertNotSame($plain, $record->token);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($plain, DB::table('audit_logs')->where('action', 'data-api.token_created')->value('changes'));
        $other = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($other)->deleteJson('/admin/api-docs/tokens/'.$id)->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $id]);
        $this->actingAs($admin)->deleteJson('/admin/api-docs/tokens/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $id]);
        Auth::forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/reports/attendance-breakdown')->assertUnauthorized();
    }

    public function test_token_management_rejects_monitor_employee_and_invalid_expiry(): void
    {
        foreach (['admin', 'pegawai'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/admin/api-docs/tokens', ['name' => 'Test', 'expires_days' => 30])->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->postJson('/admin/api-docs/tokens', ['name' => '', 'expires_days' => 91])->assertUnprocessable()->assertJsonValidationErrors(['name', 'expires_days']);
        $this->postJson('/admin/api-docs/tokens', ['name' => 'Test', 'expires_days' => 0])->assertUnprocessable()->assertJsonValidationErrors('expires_days');
        $this->postJson('/admin/api-docs/tokens', ['name' => 'Test', 'unlimited' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('unlimited');
    }

    public function test_unlimited_token_has_no_expiry_remains_read_only_and_can_be_revoked(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $response = $this->actingAs($admin)->postJson('/admin/api-docs/tokens', ['name' => 'Integrasi tetap', 'unlimited' => true])->assertCreated()->assertJsonPath('data.expires_at', null);
        $id = $response->json('data.id');
        $plain = $response->json('data.token');
        $record = $admin->tokens()->findOrFail($id);
        $this->assertNull($record->expires_at);
        $this->assertSame([SemarDataApi::ABILITY, SemarDataApi::DASHBOARD_ABILITY], $record->abilities);
        $this->withoutVite();
        $this->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page->where('data.tokens.0.expires_at', null));
        $this->travel(10)->years();
        Auth::forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/reports/attendance-breakdown?period_month=2027-01')->assertOk();
        $this->getJson('/api/v1/notifications')->assertForbidden();
        $this->actingAs($admin)->deleteJson('/admin/api-docs/tokens/'.$id)->assertNoContent();
        Auth::forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/reports/attendance-breakdown')->assertUnauthorized();
    }

    public function test_unlimited_option_does_not_bypass_a_configured_global_token_expiration(): void
    {
        config(['sanctum.expiration' => 60]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->postJson('/admin/api-docs/tokens', ['name' => 'Test', 'unlimited' => true])->assertUnprocessable()->assertJsonValidationErrors('unlimited');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_api_requires_valid_admin_token_with_breakdown_ability(): void
    {
        $this->getJson('/api/v1/reports/attendance-breakdown')->assertUnauthorized();
        $employee = User::factory()->create(['role' => 'pegawai']);
        $this->withToken($this->token($employee))->getJson('/api/v1/reports/attendance-breakdown')->assertForbidden();
        Auth::forgetGuards();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withToken($this->token($admin, ['mobile']))->getJson('/api/v1/reports/attendance-breakdown')->assertForbidden();
        Auth::forgetGuards();
        $expired = $admin->createToken('expired', [SemarDataApi::ABILITY], now()->subMinute())->plainTextToken;
        $this->withToken($expired)->getJson('/api/v1/reports/attendance-breakdown')->assertUnauthorized();
        Auth::forgetGuards();
        $inactive = User::factory()->create(['role' => 'admin_sdm', 'active' => false]);
        $this->withToken($this->token($inactive))->getJson('/api/v1/reports/attendance-breakdown')->assertForbidden();
    }

    public function test_integration_token_cannot_access_other_api_endpoints_or_write_data(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withToken($this->token($admin))->getJson('/api/v1/notifications')->assertForbidden();
        $this->postJson('/api/v1/auth/logout')->assertForbidden();
        $this->postJson('/api/v1/requests', [])->assertForbidden();
        $this->assertDatabaseCount('employee_requests', 0);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_cutoff_period_and_daily_codes_match_existing_breakdown_report(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->regularSchedule($admin);
        $employee = Employee::factory()->create(['created_at' => '2026-11-01', 'phone' => '0800000000', 'email' => 'contoh@example.test']);
        AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => '2026-12-21', 'status' => 'hadir', 'check_in_at' => '2026-12-21 00:45:00', 'check_out_at' => '2026-12-21 09:00:00', 'employee_snapshot' => ['office_id' => $employee->office_id], 'schedule_snapshot' => ['start' => '2026-12-21T07:45:00+07:00', 'end' => '2026-12-21T16:00:00+07:00', 'grace_minutes' => 0]]);
        $filters = AttendanceBreakdown::period(['period_month' => '2027-01', 'view' => 'breakdown']);
        $expected = app(ReportService::class)->attendanceRecap($admin, $filters)->firstWhere('employee_id', $employee->id);
        $response = $this->withToken($this->token($admin))->getJson('/api/v1/reports/attendance-breakdown?period_month=2027-01')->assertOk()
            ->assertJsonPath('meta.period.from', '2026-12-21')->assertJsonPath('meta.period.to', '2027-01-20')
            ->assertJsonPath('meta.period.cutoff_day', 20)->assertJsonCount(31, 'meta.dates')->assertJsonPath('meta.pagination.total', 1);
        $row = $response->json('data.0');
        $this->assertSame($employee->id, $row['employee_id']);
        $this->assertSame($expected['daily_codes']['2026-12-21'], $row['daily_codes']['2026-12-21']);
        $this->assertSame($expected['attendance_days'], $row['totals']['attendance_days']);
        $this->assertSame('-', $row['daily_codes']['2027-01-20']);
        $this->assertSame('0800000000', $row['phone']);
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_pagination_search_and_office_scope_do_not_expose_other_offices(): void
    {
        $office = Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        Employee::factory()->create(['name' => 'AA Contoh', 'office_id' => $office->id]);
        Employee::factory()->create(['name' => 'BB Contoh', 'office_id' => $office->id]);
        $outside = Employee::factory()->create(['name' => 'Rahasia Luar Cakupan']);
        $url = '/api/v1/reports/attendance-breakdown?period_mode=range&from=2026-12-21&to=2026-12-22';
        $this->withToken($this->token($admin))->getJson($url.'&per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'BB Contoh')->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.last_page', 2);
        $this->getJson($url.'&q=AA')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson($url.'&office_id='.$outside->office_id)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'&employee_id='.$outside->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_range_validation_and_dash_filter_are_supported(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        Employee::factory()->create();
        $this->withToken($this->token($admin))->getJson('/api/v1/reports/attendance-breakdown?period_mode=range&from=2027-01-01&to=2027-01-02&breakdown_code=-')->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.daily_codes.2027-01-01', '-')->assertJsonPath('meta.period.cutoff_day', null);
        foreach ([['period_mode' => 'range'], ['period_month' => '2027-13'], ['per_page' => 101], ['breakdown_code' => 'FORGED'], ['period_mode' => 'range', 'from' => '2026-12-22', 'to' => '2026-12-21'], ['period_mode' => 'range', 'from' => '2026-01-01', 'to' => '2026-12-31']] as $query) {
            $this->getJson('/api/v1/reports/attendance-breakdown?'.http_build_query($query))->assertUnprocessable();
        }
    }

    public function test_endpoint_allows_thirty_requests_then_returns_rate_limit_response(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withToken($this->token($admin));
        for ($count = 0; $count < 30; $count++) {
            $this->getJson('/api/v1/reports/attendance-breakdown')->assertOk();
        }
        $this->getJson('/api/v1/reports/attendance-breakdown')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_global_admin_can_configure_rate_limit_and_other_accounts_cannot(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $url = '/admin/api-docs/rate-limit';
        $this->actingAs($admin)->putJson($url, ['requests_per_minute' => 250])->assertOk()->assertJsonPath('data.requests_per_minute', 250);
        $this->assertSame(250, app(SemarDataApi::class)->requestsPerMinute());
        $this->assertDatabaseHas('audit_logs', ['action' => 'data-api.rate_limit_updated', 'user_id' => $admin->id]);
        $this->withoutVite()->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page
            ->where('data.rateLimit', 250)->where('data.canConfigureRateLimit', true));
        foreach ([0, 10001, 1.5] as $value) {
            $this->putJson($url, ['requests_per_minute' => $value])->assertUnprocessable();
        }
        foreach (['admin_sdm', 'admin', 'pegawai'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'all_offices' => false]))
                ->putJson($url, ['requests_per_minute' => 100])->assertForbidden();
        }
        $this->assertSame(250, app(SemarDataApi::class)->requestsPerMinute());
    }

    public function test_configured_rate_limit_is_shared_across_data_endpoints_and_tokens(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(SemarDataApi::class)->saveRequestsPerMinute($admin, 2);
        $abilities = [SemarDataApi::ABILITY, SemarDataApi::DASHBOARD_ABILITY];
        $first = $this->token($admin, $abilities);
        $second = $this->token($admin, $abilities);
        $this->withToken($first)->getJson('/api/v1/reports/dashboard')->assertOk()->assertHeader('X-RateLimit-Limit', '2');
        $this->getJson('/api/v1/reports/attendance-breakdown')->assertOk();
        Auth::forgetGuards();
        $this->withToken($second)->getJson('/api/v1/reports/dashboard/branches')->assertTooManyRequests()->assertHeader('Retry-After');
        app(SemarDataApi::class)->saveRequestsPerMinute($admin, 3);
        $this->getJson('/api/v1/reports/dashboard/branches')->assertOk()->assertHeader('X-RateLimit-Limit', '3');
        $this->getJson('/api/v1/reports/dashboard')->assertTooManyRequests();
    }

    public function test_configured_data_limit_can_exceed_the_mobile_api_limit(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        app(SemarDataApi::class)->saveRequestsPerMinute($admin, 200);
        $this->withToken($this->token($admin, [SemarDataApi::DASHBOARD_ABILITY]));
        for ($count = 0; $count < 121; $count++) {
            $this->getJson('/api/v1/reports/dashboard?date=invalid')->assertUnprocessable();
        }
    }

    public function test_token_copy_decrypts_only_owned_integration_tokens_and_keeps_secrets_out_of_metadata(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $issued = $this->actingAs($admin)->postJson('/admin/api-docs/tokens', ['name' => 'Salin ulang', 'expires_days' => 7])
            ->assertCreated()->json('data');
        $record = $admin->tokens()->findOrFail($issued['id']);
        $ciphertext = $record->getAttribute('encrypted_token');
        $this->assertNotSame($issued['token'], $ciphertext);
        $this->assertSame($issued['token'], Crypt::decryptString($ciphertext));
        $this->assertSame(hash('sha256', explode('|', $issued['token'], 2)[1]), $record->token);
        $url = '/admin/api-docs/tokens/'.$record->id.'/copy';
        $this->postJson($url)->assertOk()->assertJsonPath('data.token', $issued['token'])->assertHeader('Cache-Control', 'no-store, private');
        $this->withoutVite()->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page
            ->where('data.tokens.0.copy_available', true)->where('data.tokens.0.copy_url', route('api-docs.tokens.copy', $record->id))
            ->missing('data.tokens.0.token')->missing('data.tokens.0.encrypted_token'));
        $this->assertStringNotContainsString($issued['token'], DB::table('audit_logs')->where('action', 'data-api.token_copied')->value('changes'));
        $other = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($other)->postJson($url)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'pegawai']))->postJson($url)->assertForbidden();
        $this->actingAs($admin)->deleteJson('/admin/api-docs/tokens/'.$record->id)->assertNoContent();
        $this->postJson($url)->assertNotFound();
    }

    public function test_old_expired_and_mobile_tokens_cannot_be_copied(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $old = $admin->createToken(SemarDataApi::TOKEN_PREFIX.'lama', [SemarDataApi::ABILITY]);
        $mobile = $admin->createToken('mobile', ['mobile']);
        $this->actingAs($admin)->postJson('/admin/api-docs/tokens/'.$old->accessToken->id.'/copy')->assertConflict();
        $this->postJson('/admin/api-docs/tokens/'.$mobile->accessToken->id.'/copy')->assertNotFound();
        $issued = $this->postJson('/admin/api-docs/tokens', ['name' => 'Expired', 'expires_days' => 1])->assertCreated()->json('data');
        DB::table('personal_access_tokens')->where('id', $issued['id'])->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/admin/api-docs/tokens/'.$issued['id'].'/copy')->assertConflict();
        $this->withoutVite()->get('/admin/api-docs')->assertInertia(fn (Assert $page) => $page->where('data.tokens.0.copy_available', false));
    }

    public function test_documentation_office_options_are_limited_to_account_scope(): void
    {
        $this->withoutVite();
        $office = Office::factory()->create();
        Office::factory()->create();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $this->actingAs($admin)->get('/admin/api-docs')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('data.offices', 1)->where('data.offices.0.id', $office->id)->where('data.offices.0.name', $office->name));
    }

    public function test_app_header_must_match_bound_token_and_legacy_tokens_remain_usable(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $issued = $this->actingAs($admin)->postJson('/admin/api-docs/tokens', [
            'name' => 'Dashboard SDM', 'app_code' => 'dashboard_sdm', 'expires_days' => 7,
        ])->assertCreated()->assertJsonPath('data.app_code', 'dashboard_sdm')->json('data');
        Auth::forgetGuards();
        $this->withToken($issued['token'])->getJson('/api/v1/reports/dashboard')->assertForbidden();
        $this->withHeader('App', 'wrong_app')->getJson('/api/v1/reports/dashboard')->assertForbidden();
        $this->withHeader('App', 'dashboard_sdm')->getJson('/api/v1/reports/dashboard')->assertOk();
        $this->getJson('/api/v1/reports/attendance-breakdown')->assertOk();
        $this->getJson('/api/v1/reports/dashboard/attendance-composition')->assertOk();
        Auth::forgetGuards();
        $legacy = $this->token($admin, [SemarDataApi::DASHBOARD_ABILITY]);
        $this->withToken($legacy)->withHeader('App', '')->getJson('/api/v1/reports/dashboard')->assertOk();
        Auth::forgetGuards();
        $this->actingAs($admin)->withHeader('Authorization', '')->postJson('/admin/api-docs/tokens', [
            'name' => 'Invalid', 'app_code' => 'spaces not allowed', 'expires_days' => 7,
        ])->assertUnprocessable();
    }
}
