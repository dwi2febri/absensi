<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class HomeBanners
{
    private const DEFAULTS = [
        ['id' => 'integritas', 'title' => 'Integritas dimulai dari diri sendiri', 'active' => true],
        ['id' => 'keamanan-akun', 'title' => 'Jaga akun, lindungi data', 'active' => true],
        ['id' => 'laporkan-kecurangan', 'title' => 'Lihat kecurangan? Berani laporkan!', 'active' => true],
    ];

    public function values(): array
    {
        $stored = DB::table('application_settings')->where('key', 'home_banners')->value('value');

        return $stored ? json_decode($stored, true, 512, JSON_THROW_ON_ERROR) : ['enabled' => true, 'items' => self::DEFAULTS];
    }

    public function presentation(bool $activeOnly = false): array
    {
        $settings = $this->values();
        $items = $activeOnly && ! $settings['enabled'] ? [] : $settings['items'];

        return ['enabled' => $settings['enabled'], 'items' => collect($items)
            ->filter(fn (array $item): bool => ! $activeOnly || $item['active'])
            ->map(fn (array $item): array => [
                'id' => $item['id'], 'title' => $item['title'], 'active' => $item['active'],
                'image_url' => route('home-banners.image', $item['id']),
            ])->values()->all()];
    }

    public function imagePath(string $id): string
    {
        $item = collect($this->values()['items'])->firstWhere('id', $id);
        abort_unless($item, 404);
        if (isset($item['path'])) {
            abort_unless(str_starts_with($item['path'], 'home-banners/'), 404);

            return Storage::disk('local')->path($item['path']);
        }
        abort_unless(in_array($id, array_column(self::DEFAULTS, 'id'), true), 404);

        return resource_path('images/banners/'.$id.'.webp');
    }

    /** @param list<array{id: string, title: string, active: bool}> $items
     * @param  list<UploadedFile>  $uploads
     */
    public function save(User $actor, bool $enabled, array $items, array $uploads): void
    {
        $created = [];
        try {
            DB::transaction(function () use ($actor, $enabled, $items, $uploads, &$created): void {
                DB::table('application_settings')->where('key', 'home_banners')->lockForUpdate()->first();
                $existing = collect($this->values()['items'])->keyBy('id');
                $next = [];
                foreach ($items as $item) {
                    if (! $existing->has($item['id'])) {
                        throw ValidationException::withMessages(['items' => 'Daftar banner berubah. Muat ulang halaman sebelum menyimpan.']);
                    }
                    $next[] = [...$existing[$item['id']], 'title' => $item['title'], 'active' => (bool) $item['active']];
                }
                if (count($next) + count($uploads) > 10) {
                    throw ValidationException::withMessages(['images' => 'Maksimal 10 banner. Hapus beberapa banner terlebih dahulu.']);
                }
                foreach ($uploads as $file) {
                    $id = (string) Str::uuid();
                    $path = 'home-banners/'.$id.'.webp';
                    $image = imagecreatefromstring($file->getContent());
                    if ($image === false) {
                        throw ValidationException::withMessages(['images' => 'Gambar banner tidak dapat dibaca.']);
                    }
                    $width = min(1600, imagesx($image));
                    $height = max(1, (int) round(imagesy($image) * $width / imagesx($image)));
                    $canvas = imagecreatetruecolor($width, $height);
                    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
                    imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
                    ob_start();
                    imagewebp($canvas, null, 85);
                    $bytes = ob_get_clean();
                    if (! Storage::disk('local')->put($path, $bytes)) {
                        throw new \RuntimeException('Banner tidak dapat disimpan.');
                    }
                    $created[] = $path;
                    $next[] = ['id' => $id, 'title' => Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 100, ''), 'active' => true, 'path' => $path];
                }
                $value = ['enabled' => $enabled, 'items' => $next];
                DB::table('application_settings')->updateOrInsert(['key' => 'home_banners'], ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                Access::audit($actor, 'settings.home-banners', 'application', $value);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($created);
            throw $exception;
        }
    }
}
