<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HomeBanners;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomeBannersTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_initial_banners_are_ordered_and_images_are_optimized_webp(): void
    {
        $user = User::factory()->create(['role' => 'pegawai']);
        $this->withToken($user->createToken('PWA', ['mobile'])->plainTextToken)
            ->getJson('/api/v1/home/banners')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.enabled', true)->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.id', 'integritas')->assertJsonPath('data.items.1.id', 'keamanan-akun');
        $this->get(route('home-banners.image', 'integritas'))->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/home-banners/unknown/image')->assertNotFound();
        foreach (['integritas', 'keamanan-akun', 'laporkan-kecurangan'] as $id) {
            $size = getimagesize(app(HomeBanners::class)->imagePath($id));
            $this->assertSame(1047, $size[0]);
            $this->assertSame(189, $size[1]);
            $this->assertSame('image/webp', $size['mime']);
        }
        $this->assertStringContainsString('v=349x63-v4', app(HomeBanners::class)->presentation()['items'][0]['image_url']);

    }

    public function test_upgrade_activates_the_three_redesigned_banners_and_preserves_a_rollback_backup(): void
    {
        $previous = ['enabled' => false, 'items' => [
            ['id' => 'old-upload', 'title' => 'Banner lama', 'active' => false, 'path' => 'home-banners/old.webp'],
        ]];
        DB::table('application_settings')->insert(['key' => 'home_banners', 'value' => json_encode($previous), 'created_at' => now(), 'updated_at' => now()]);
        $otherSettings = DB::table('application_settings')->where('key', 'application')->value('value');
        $migration = require database_path('migrations/2026_12_31_040419_activate_redesigned_home_banners.php');

        $migration->up();

        $current = app(HomeBanners::class)->values();
        $this->assertTrue($current['enabled']);
        $this->assertSame(['integritas', 'keamanan-akun', 'laporkan-kecurangan'], array_column($current['items'], 'id'));
        $this->assertSame([true, true, true], array_column($current['items'], 'active'));
        $this->assertCount(3, app(HomeBanners::class)->presentation(activeOnly: true)['items']);
        $backup = DB::table('application_settings')->where('key', 'home_banners_before_349x63_v4')->value('value');
        $this->assertSame($previous, json_decode($backup, true));
        $this->assertSame($otherSettings, DB::table('application_settings')->where('key', 'application')->value('value'));

        $migration->up();
        $this->assertSame($previous, json_decode(DB::table('application_settings')->where('key', 'home_banners_before_349x63_v4')->value('value'), true));
        $migration->down();
        $this->assertSame($previous, app(HomeBanners::class)->values());
        $this->assertDatabaseMissing('application_settings', ['key' => 'home_banners_before_349x63_v4']);
    }

    public function test_global_and_individual_toggles_and_order_are_saved_without_changing_other_settings(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $items = array_reverse(app(HomeBanners::class)->values()['items']);
        $items[1]['active'] = false;
        $this->actingAs($admin)->from('/admin/settings')->post('/admin/settings/home-banners', ['enabled' => true, 'items' => $items])->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $this->getJson('/api/v1/home/banners')->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.0.id', 'laporkan-kecurangan');
        $this->post('/admin/settings/home-banners', ['enabled' => false, 'items' => $items])->assertSessionHasNoErrors();
        $this->getJson('/api/v1/home/banners')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonCount(0, 'data.items');
        $this->assertCount(3, app(HomeBanners::class)->values()['items']);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_upload_is_reencoded_and_empty_existing_list_works_with_multipart_json(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]);
        $upload = UploadedFile::fake()->image('Banner baru.png', 1200, 400);
        $this->actingAs($admin)->post('/admin/settings/home-banners', [
            'enabled' => true, 'items_json' => '[]', 'images' => [$upload],
        ])->assertSessionHasNoErrors();
        $items = app(HomeBanners::class)->values()['items'];
        $this->assertCount(1, $items);
        Storage::disk('local')->assertExists($items[0]['path']);
        $this->assertSame('Banner baru', $items[0]['title']);
        $bytes = Storage::disk('local')->get($items[0]['path']);
        $this->assertSame('image/webp', getimagesizefromstring($bytes)['mime']);
        $this->assertLessThan($upload->getSize(), strlen($bytes));
        $this->get(route('home-banners.image', $items[0]['id']))->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_jpg_upload_is_compressed_to_webp_with_the_banner_display_ratio(): void
    {
        Storage::fake('local');
        $upload = UploadedFile::fake()->image('Banner.jpg', 2400, 800);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/settings/home-banners', ['enabled' => true, 'items' => [], 'images' => [$upload]])
            ->assertSessionHasNoErrors();

        $item = app(HomeBanners::class)->values()['items'][0];
        $bytes = Storage::disk('local')->get($item['path']);
        $size = getimagesizefromstring($bytes);
        $this->assertSame('image/webp', $size['mime']);
        $this->assertSame(1047, $size[0]);
        $this->assertSame(189, $size[1]);
        $this->assertLessThan($upload->getSize(), strlen($bytes));
    }

    public function test_exact_display_size_is_accepted_and_not_upscaled(): void
    {
        Storage::fake('local');
        $upload = UploadedFile::fake()->image('349x63.png', 349, 63);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/settings/home-banners', ['enabled' => true, 'items' => [], 'images' => [$upload]])
            ->assertSessionHasNoErrors();

        $item = app(HomeBanners::class)->values()['items'][0];
        $size = getimagesizefromstring(Storage::disk('local')->get($item['path']));
        $this->assertSame(349, $size[0]);
        $this->assertSame(63, $size[1]);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_portrait_upload_is_center_cropped_without_stretching(): void
    {
        Storage::fake('local');
        $image = imagecreatetruecolor(698, 1200);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 0, 400, 697, 800, imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagepng($image);
        $upload = UploadedFile::fake()->createWithContent('portrait.png', ob_get_clean());

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->post('/admin/settings/home-banners', ['enabled' => true, 'items' => [], 'images' => [$upload]])
            ->assertSessionHasNoErrors();

        $item = app(HomeBanners::class)->values()['items'][0];
        $result = imagecreatefromstring(Storage::disk('local')->get($item['path']));
        $this->assertSame(698, imagesx($result));
        $this->assertSame(126, imagesy($result));
        $color = imagecolorsforindex($result, imagecolorat($result, 0, 0));
        $this->assertLessThan(10, $color['red']);
        $this->assertGreaterThan(240, $color['blue']);
    }

    public function test_existing_uploaded_banner_can_be_cropped_without_changing_its_identity_or_order(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $oldPath = 'home-banners/legacy.webp';
        Storage::disk('local')->put($oldPath, 'original retained');
        $items = [
            ['id' => 'legacy-banner', 'title' => 'Banner lama', 'active' => false, 'path' => $oldPath],
            ['id' => 'integritas', 'title' => 'Integritas', 'active' => true],
        ];
        DB::table('application_settings')->insert([
            'key' => 'home_banners', 'value' => json_encode(['enabled' => true, 'items' => $items]), 'updated_at' => now(),
        ]);
        $oldUrl = app(HomeBanners::class)->presentation()['items'][0]['image_url'];

        $this->actingAs($admin)->post('/admin/settings/home-banners', [
            'enabled' => true, 'items' => $items,
            'replacements' => ['legacy-banner' => UploadedFile::fake()->image('cropped.webp', 1047, 189)],
        ])->assertSessionHasNoErrors();

        $saved = app(HomeBanners::class)->values()['items'];
        $this->assertSame(['legacy-banner', 'integritas'], array_column($saved, 'id'));
        $this->assertSame('Banner lama', $saved[0]['title']);
        $this->assertFalse($saved[0]['active']);
        $this->assertSame($items[1], $saved[1]);
        $this->assertNotSame($oldPath, $saved[0]['path']);
        Storage::disk('local')->assertExists($oldPath);
        $size = getimagesizefromstring(Storage::disk('local')->get($saved[0]['path']));
        $this->assertSame(1047, $size[0]);
        $this->assertSame(189, $size[1]);
        $this->assertNotSame($oldUrl, app(HomeBanners::class)->presentation()['items'][0]['image_url']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_default_banner_can_be_replaced_with_a_saved_crop(): void
    {
        Storage::fake('local');
        $items = app(HomeBanners::class)->values()['items'];

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->post('/admin/settings/home-banners', [
            'enabled' => true, 'items' => $items,
            'replacements' => ['integritas' => UploadedFile::fake()->image('crop.png', 349, 63)],
        ])->assertSessionHasNoErrors();

        $saved = app(HomeBanners::class)->values()['items'];
        $this->assertSame('integritas', $saved[0]['id']);
        Storage::disk('local')->assertExists($saved[0]['path']);
        $this->get(route('home-banners.image', 'integritas'))->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    public function test_crop_for_unknown_or_removed_banner_is_rejected_without_writing_files(): void
    {
        Storage::fake('local');
        $items = app(HomeBanners::class)->values()['items'];
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));

        foreach (['unknown', 'integritas'] as $id) {
            $this->post('/admin/settings/home-banners', [
                'enabled' => true, 'items' => [$items[1], $items[2]],
                'replacements' => [$id => UploadedFile::fake()->image('crop.png', 349, 63)],
            ])->assertSessionHasErrors('replacements');
        }

        $this->assertSame($items, app(HomeBanners::class)->values()['items']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_only_global_managers_can_change_banners(): void
    {
        $data = ['enabled' => false, 'items' => []];
        $this->post('/admin/settings/home-banners', $data)->assertRedirect('/login');
        foreach ([['role' => 'pegawai'], ['role' => 'admin', 'all_offices' => true], ['role' => 'admin_sdm', 'all_offices' => false]] as $attributes) {
            $this->actingAs(User::factory()->create($attributes))->post('/admin/settings/home-banners', $data)->assertForbidden();
        }
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_invalid_uploads_unknown_ids_and_duplicate_ids_leave_settings_unchanged(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $items = app(HomeBanners::class)->values()['items'];
        foreach ([
            UploadedFile::fake()->create('banner.svg', 1, 'image/svg+xml'),
            UploadedFile::fake()->image('tiny.png', 40, 40),
            UploadedFile::fake()->image('large.png', 1200, 400)->size(2049),
        ] as $file) {
            $this->post('/admin/settings/home-banners', ['enabled' => true, 'items' => $items, 'images' => [$file]])->assertSessionHasErrors('images.0');
        }
        $this->post('/admin/settings/home-banners', ['enabled' => true, 'items' => [['id' => '../secret', 'title' => 'Invalid', 'active' => true]]])->assertSessionHasErrors('items');
        $this->post('/admin/settings/home-banners', ['enabled' => true, 'items' => [$items[0], $items[0]]])->assertSessionHasErrors('items.0.id');
        $this->assertSame($items, app(HomeBanners::class)->values()['items']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
