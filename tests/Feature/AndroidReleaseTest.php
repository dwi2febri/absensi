<?php

namespace Tests\Feature;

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

    private function apk(int $paddingBytes = 0): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'apk');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', 'manifest');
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

    public function test_initial_check_has_no_required_release(): void
    {
        $this->getJson('/api/v1/android/latest')->assertOk()->assertExactJson(['available' => false])->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_chunks_can_be_retried_and_publish_only_after_the_whole_apk_arrives(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin);
        $id = (string) Str::uuid();
        $bytes = $this->apk(786432)->get();
        $chunks = str_split($bytes, 786432);
        $payload = ['version' => '1.1.3', 'build_number' => 3012, 'upload_id' => $id, 'upload_size' => strlen($bytes)];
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
        $this->assertSame($bytes, Storage::disk('local')->get($release->path));
        $this->assertSame(hash('sha256', $bytes), $release->sha256);
        Storage::disk('local')->assertMissing('android-release-uploads/'.$admin->id.'/'.$id.'/0');
    }

    public function test_global_admin_can_publish_and_public_clients_can_download_the_exact_apk(): void
    {
        Storage::fake('local');
        $file = $this->apk();
        $hash = hash_file('sha256', $file->getRealPath());
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/apk-releases', ['version' => '1.1.2', 'build_number' => 3011, 'notes' => 'Perbaikan lokasi', 'apk' => $file])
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
            'version' => '1.1.3',
            'build_number' => 3012,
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
        $this->post('/admin/apk-releases', ['version' => '1.1.2', 'build_number' => 3011, 'apk' => UploadedFile::fake()->createWithContent('fake.apk', 'invalid')])->assertSessionHasErrors('apk');
        $this->assertDatabaseCount('android_releases', 0);
        $this->post('/admin/apk-releases', ['version' => '1.1.2', 'build_number' => 3011, 'apk' => $this->apk()])->assertSessionHasNoErrors();
        $this->post('/admin/apk-releases', ['version' => '1.1.3', 'build_number' => 3010, 'apk' => $this->apk()])->assertSessionHasErrors('build_number');
        $this->post('/admin/apk-releases', ['version' => '1.1.3', 'build_number' => 3011, 'apk' => $this->apk()])->assertSessionHasErrors('build_number');
        $this->post('/admin/apk-releases', ['version' => '1.0.0', 'build_number' => 3012, 'apk' => $this->apk()])->assertSessionHasErrors('build_number');
        $this->assertDatabaseCount('android_releases', 1);
    }

    public function test_missing_release_file_fails_closed_instead_of_reporting_no_update(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->post('/admin/apk-releases', ['version' => '1.1.2', 'build_number' => 3011, 'apk' => $this->apk()])->assertSessionHasNoErrors();
        Storage::disk('local')->delete(DB::table('android_releases')->value('path'));
        $this->getJson('/api/v1/android/latest')->assertStatus(503);
        $this->get('/api/v1/android/releases/1/download')->assertNotFound();
    }
}
