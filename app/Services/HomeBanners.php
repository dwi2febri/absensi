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
                'image_url' => route('home-banners.image', ['id' => $item['id'], ...isset($item['path']) ? ['v' => substr(hash('sha256', $item['path']), 0, 12)] : ['v' => '349x63-v4']]),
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
     * @param  array<string, UploadedFile>  $replacements
     */
    public function save(User $actor, bool $enabled, array $items, array $uploads, array $replacements = []): void
    {
        $created = [];
        try {
            DB::transaction(function () use ($actor, $enabled, $items, $uploads, $replacements, &$created): void {
                DB::table('application_settings')->where('key', 'home_banners')->lockForUpdate()->first();
                $existing = collect($this->values()['items'])->keyBy('id');
                if (array_diff(array_keys($replacements), array_column($items, 'id')) !== []) {
                    throw ValidationException::withMessages(['replacements' => 'Banner yang akan disesuaikan tidak tersedia dalam daftar. Muat ulang halaman.']);
                }
                $next = [];
                foreach ($items as $item) {
                    if (! $existing->has($item['id'])) {
                        throw ValidationException::withMessages(['items' => 'Daftar banner berubah. Muat ulang halaman sebelum menyimpan.']);
                    }
                    $updated = [...$existing[$item['id']], 'title' => $item['title'], 'active' => (bool) $item['active']];
                    if (isset($replacements[$item['id']])) {
                        $updated['path'] = $this->storeImage($replacements[$item['id']]);
                        $created[] = $updated['path'];
                    }
                    $next[] = $updated;
                }
                if (count($next) + count($uploads) > 10) {
                    throw ValidationException::withMessages(['images' => 'Maksimal 10 banner. Hapus beberapa banner terlebih dahulu.']);
                }
                foreach ($uploads as $file) {
                    $id = (string) Str::uuid();
                    $path = $this->storeImage($file);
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

    private function storeImage(UploadedFile $file): string
    {
        $path = 'home-banners/'.Str::uuid().'.webp';
        $image = imagecreatefromstring($file->getContent());
        if ($image === false) {
            throw ValidationException::withMessages(['images' => 'Gambar banner tidak dapat dibaca.']);
        }
        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);
        $cropWidth = min($sourceWidth, $sourceHeight * 349 / 63);
        $cropHeight = $cropWidth * 63 / 349;
        $multiplier = max(1, min(3, (int) floor(min($cropWidth / 349, $cropHeight / 63))));
        $width = 349 * $multiplier;
        $height = 63 * $multiplier;
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, (int) round(($sourceWidth - $cropWidth) / 2), (int) round(($sourceHeight - $cropHeight) / 2), $width, $height, (int) round($cropWidth), (int) round($cropHeight));
        ob_start();
        imagewebp($canvas, null, 85);
        $bytes = ob_get_clean();
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new \RuntimeException('Banner tidak dapat disimpan.');
        }

        return $path;
    }
}
