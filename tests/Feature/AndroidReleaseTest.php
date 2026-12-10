<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class AndroidReleaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function apk(string $version = '1.1.3', int $build = 3012, int $paddingBytes = 0, string $package = 'com.bkkjateng.siabsen', bool $utf8 = false): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'apk');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', $this->manifest($version, $build, $package, $utf8));
        $zip->addFromString('classes.dex', 'dex');
        if ($paddingBytes > 0) {
            $zip->addFromString('assets/padding', str_repeat('a', $paddingBytes));
            $zip->setCompressionName('assets/padding', ZipArchive::CM_STORE);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return UploadedFile::fake()->createWithContent('SEMAR.apk', $bytes);
    }

    private function manifest(string $version, int $build, string $package, bool $utf8): string
    {
        $names = ['manifest', 'package', $package, 'versionName', $version, 'versionCode', 'http://schemas.android.com/apk/res/android'];
        $offsets = $strings = '';
        foreach ($names as $value) {
            $offsets .= pack('V', strlen($strings));
            $strings .= $utf8
                ? pack('CC', strlen($value), strlen($value)).$value."\0"
                : pack('v', strlen($value)).mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')."\0\0";
        }
        $strings .= str_repeat("\0", (4 - strlen($strings) % 4) % 4);
        $stringsStart = 28 + strlen($offsets);
        $pool = pack('vvVVVVVV', 1, 28, $stringsStart + strlen($strings), count($names), 0, $utf8 ? 0x100 : 0, $stringsStart, 0).$offsets.$strings;
        $attributes = pack('VVVvCCV', 0xFFFFFFFF, 1, 2, 8, 0, 3, 2)
            .pack('VVVvCCV', 6, 3, 4, 8, 0, 3, 4)
            .pack('VVVvCCV', 6, 5, 0xFFFFFFFF, 8, 0, 0x10, $build);
        $root = pack('vvVVVVVvvvvvv', 0x0102, 16, 36 + strlen($attributes), 1, 0xFFFFFFFF, 0xFFFFFFFF, 0, 20, 20, 3, 0, 0, 0).$attributes;

        return pack('vvV', 3, 8, 8 + strlen($pool) + strlen($root)).$pool.$root;
    }

    public function test_initial_check_has_no_required_release(): void
    {
        $this->getJson('/api/v1/android/latest')->assertOk()->assertExactJson(['available' => false])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_catalog_requires_password_for_release_details_and_download(): void
    {
        Storage::fake('local');
        $this->withoutVite()->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/apk-releases', ['notes' => 'Perbaikan radius kantor', 'apk' => $this->apk()])
            ->assertSessionHasNoErrors();
        $release = DB::table('android_releases')->sole();
        $download = route('apk.download', $release->id);
        $this->app['auth']->forgetGuards();
        $this->get('/apk')->assertOk()->assertSee('Kata sandi unduhan')->assertDontSee('Perbaikan radius kantor');
        $this->get($download)->assertRedirect('/apk');
        $this->post('/apk', ['password' => 'salah'])->assertRedirect('/apk')->assertSessionHasErrors('password');
        $this->post('/apk', ['password' => 'bkkbisa'])->assertRedirect('/apk');
        $this->get('/apk')->assertOk()->assertSee('Build 3012')->assertSee('Perbaikan radius kantor')->assertSee($download);
        $this->get($download)->assertDownload('SEMAR-1.1.3-3012.apk');
        $this->post('/apk/lock')->assertRedirect('/apk');
        $this->get($download)->assertRedirect('/apk');
    }

    public function test_only_global_admin_can_change_catalog_password_and_the_old_unlock_expires(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]));
        $this->put('/admin/settings/apk-password', ['password' => 'SEMARTes2026'])->assertForbidden();
        $this->post('/apk', ['password' => 'bkkbisa'])->assertRedirect('/apk');
        $this->get('/apk')->assertOk()->assertDontSee('Kata sandi unduhan');

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->put('/admin/settings/apk-password', ['password' => 'SEMARTes2026'])
            ->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $value = DB::table('application_settings')->where('key', 'apk_catalog_password')->value('value');
        $this->assertTrue(password_verify('SEMARTes2026', json_decode($value, true, 512, JSON_THROW_ON_ERROR)));
        $this->assertDatabaseHas('audit_logs', ['subject' => 'apk_catalog_password', 'changes' => '[]']);
        $this->get('/apk')->assertOk()->assertSee('Kata sandi unduhan');
        $this->post('/apk', ['password' => 'bkkbisa'])->assertSessionHasErrors('password');
        $this->post('/apk', ['password' => 'SEMARTes2026'])->assertRedirect('/apk');
        $this->get('/apk')->assertOk()->assertSee('Riwayat versi');
    }

    public function test_catalog_counts_distinct_active_android_employees_and_records_catalog_downloads(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->withoutVite()->actingAs($admin)->post('/admin/apk-releases', [
            'apk' => $this->apk(),
        ])->assertSessionHasNoErrors();
        $release = DB::table('android_releases')->sole();
        $android = Employee::factory()->create(['active' => true]);
        $otherPlatform = Employee::factory()->create(['active' => true]);
        $revoked = Employee::factory()->create(['active' => true]);
        $inactive = Employee::factory()->create(['active' => false]);

        foreach ([
            [$android, 'android', true], [$android, 'android', true],
            [$otherPlatform, 'ios', true], [$revoked, 'android', false], [$inactive, 'android', true],
        ] as $index => [$employee, $platform, $active]) {
            EmployeeDevice::register($employee, [
                'device_id' => 'catalog-test-'.$index,
                'name' => 'Perangkat tes',
                'platform' => $platform,
            ])->update(['active' => $active]);
        }

        $download = route('apk.download', $release->id);
        $this->get($download)->assertRedirect('/apk');
        $this->post('/apk', ['password' => 'bkkbisa'])->assertRedirect('/apk');
        $this->head($download)->assertOk();
        $this->get(route('android.download', $release->id))->assertDownload();
        $this->get(route('apk.download', 999999))->assertNotFound();
        $this->get('/apk')->assertViewHas('activeAndroidUsers', 1)->assertViewHas('downloads', 0);

        $this->get($download)->assertDownload();
        $this->get($download)->assertDownload();
        $this->get('/apk')->assertViewHas('downloads', 2)->assertSee('2 unduhan');
        $this->delete(route('android.release.destroy', $release->id))->assertRedirect('/admin/apk-releases');
        $this->get('/apk')->assertViewHas('downloads', 2)->assertSee('Belum ada APK yang tersedia.');
    }

    public function test_deleting_latest_release_removes_the_file_and_falls_back_to_previous_build(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        foreach ([3011 => '1.1.2', 3012 => '1.1.3'] as $build => $version) {
            $this->post('/admin/apk-releases', ['apk' => $this->apk($version, $build)])->assertSessionHasNoErrors();
        }
        $release = DB::table('android_releases')->where('build_number', 3012)->sole();
        $url = route('android.release.destroy', $release->id);
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))->delete($url)->assertForbidden();
        Storage::disk('local')->assertExists($release->path);

        $this->actingAs($admin)->delete($url)->assertRedirect('/admin/apk-releases');
        $this->assertDatabaseMissing('android_releases', ['id' => $release->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'android.release.delete', 'subject' => (string) $release->id]);
        Storage::disk('local')->assertMissing($release->path);
        $this->get(route('android.download', $release->id))->assertNotFound();
        $this->getJson('/api/v1/android/latest')->assertOk()->assertJsonPath('build_number', 3011);
    }

    public function test_chunks_can_be_retried_and_publish_only_after_the_whole_apk_arrives(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        $id = (string) Str::uuid();
        $bytes = $this->apk(paddingBytes: 786432, utf8: true)->get();
        $chunks = str_split($bytes, 786432);
        $payload = ['upload_id' => $id, 'upload_size' => strlen($bytes)];
        $send = fn (int $index) => $this->postJson('/admin/apk-releases?upload=chunk', [
            'upload_id' => $id, 'index' => $index,
            'chunk' => UploadedFile::fake()->createWithContent('part', $chunks[$index]),
        ]);

        $send(0)->assertOk()->assertJsonPath('index', 0);
        $send(0)->assertOk()->assertJsonPath('index', 0);
        $this->postJson('/admin/apk-releases', $payload)->assertUnprocessable()->assertJsonValidationErrors('upload_id');
        $this->assertDatabaseCount('android_releases', 0);
        $send(1)->assertOk()->assertJsonPath('index', 1);

        $this->post('/admin/apk-releases', $payload)->assertRedirect('/admin/apk-releases')->assertSessionHasNoErrors();
        $release = DB::table('android_releases')->sole();
        $this->assertDatabaseHas('android_releases', ['version' => '1.1.3', 'build_number' => 3012]);
        $this->assertSame($bytes, Storage::disk('local')->get($release->path));
        $this->assertSame(hash('sha256', $bytes), $release->sha256);
        Storage::disk('local')->assertMissing('android-release-uploads/'.$admin->id.'/'.$id.'/0');
    }

    public function test_global_admin_can_publish_and_public_clients_can_download_the_exact_apk(): void
    {
        Storage::fake('local');
        $file = $this->apk('1.1.2', 3011);
        $hash = hash_file('sha256', $file->getRealPath());
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/apk-releases', ['version' => '9.9.9', 'build_number' => 9999, 'notes' => 'Perbaikan lokasi', 'apk' => $file])
            ->assertRedirect('/admin/apk-releases')->assertSessionHasNoErrors();
        $row = DB::table('android_releases')->sole();
        Storage::disk('local')->assertExists($row->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'android.release']);
        $this->assertDatabaseHas('android_releases', ['version' => '1.1.2', 'build_number' => 3011, 'sha256' => $hash]);
        $response = $this->getJson('/api/v1/android/latest')->assertOk()->assertJsonPath('build_number', 3011)->assertJsonPath('sha256', $hash);
        $download = $this->get($response->json('download_url'))->assertOk()->assertDownload('SEMAR-1.1.2-3011.apk');
        $this->assertSame($hash, hash('sha256', $download->streamedContent()));
        $this->withoutVite()->get('/admin/apk-releases')->assertOk();
    }

    public function test_chunk_upload_can_exceed_the_publish_limit_in_the_same_minute(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $id = (string) Str::uuid();

        for ($index = 0; $index < 11; $index++) {
            $this->postJson('/admin/apk-releases?upload=chunk', [
                'upload_id' => $id,
                'index' => $index,
                'chunk' => UploadedFile::fake()->createWithContent('part', 'bytes'),
            ])->assertOk()->assertJsonPath('index', $index)->assertHeaderMissing('X-RateLimit-Limit');
        }

        $this->postJson('/admin/apk-releases/chunks', [
            'upload_id' => $id,
            'index' => 11,
            'chunk' => UploadedFile::fake()->createWithContent('part', 'bytes'),
        ])->assertOk()->assertHeaderMissing('X-RateLimit-Limit');

        $this->post('/admin/apk-releases', [
            'apk' => $this->apk(),
        ])->assertSessionHasNoErrors()->assertHeader('X-RateLimit-Limit', '10');
        $this->assertDatabaseHas('android_releases', ['build_number' => 3012]);
    }

    public function test_unauthenticated_and_scoped_admin_cannot_publish_global_releases(): void
    {
        $this->post('/admin/apk-releases')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))
            ->post('/admin/apk-releases')->assertForbidden();
        $this->postJson('/admin/apk-releases?upload=chunk')->assertForbidden();
        $this->get('/admin/apk-releases')->assertForbidden();
        $this->assertDatabaseCount('android_releases', 0);
    }

    public function test_invalid_apk_and_non_increasing_build_are_rejected(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->post('/admin/apk-releases', ['apk' => UploadedFile::fake()->createWithContent('fake.apk', 'invalid')])->assertSessionHasErrors('apk');
        $this->assertDatabaseCount('android_releases', 0);
        $this->post('/admin/apk-releases', ['apk' => $this->apk('1.1.2', 3011)])->assertSessionHasNoErrors();
        $this->post('/admin/apk-releases', ['apk' => $this->apk('1.1.3', 3010)])->assertSessionHasErrors('apk');
        $this->post('/admin/apk-releases', ['apk' => $this->apk('1.1.3', 3011)])->assertSessionHasErrors('apk');
        $this->post('/admin/apk-releases', ['apk' => $this->apk('1.0.0', 3012)])->assertSessionHasErrors('apk');
        $this->assertDatabaseCount('android_releases', 1);
    }

    public function test_apk_from_another_android_package_is_not_published(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->post('/admin/apk-releases', [
            'apk' => $this->apk(package: 'com.example.other'),
        ])->assertSessionHasErrors(['apk' => 'Pilih APK SEMAR dengan paket com.bkkjateng.siabsen.']);

        $this->assertDatabaseCount('android_releases', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('android-releases'));
    }

    public function test_missing_release_file_fails_closed_instead_of_reporting_no_update(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->post('/admin/apk-releases', ['apk' => $this->apk('1.1.2', 3011)])->assertSessionHasNoErrors();
        Storage::disk('local')->delete(DB::table('android_releases')->value('path'));
        $this->getJson('/api/v1/android/latest')->assertStatus(503);
        $this->get('/api/v1/android/releases/1/download')->assertNotFound();
    }
}
