<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HomeBanners;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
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

    public function test_jpg_upload_is_compressed_to_webp_and_resized_proportionally(): void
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
        $this->assertSame(1600, $size[0]);
        $this->assertSame(533, $size[1]);
        $this->assertLessThan($upload->getSize(), strlen($bytes));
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
