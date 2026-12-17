<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeePhotos
{
    public static function path(int $employeeId): string
    {
        return 'employee-photos/'.$employeeId.'.jpg';
    }

    public function version(Employee $employee): int|string|null
    {
        return $this->versionFor($employee->id);
    }

    public function directoryAvatarPath(int $employeeId): ?string
    {
        $version = $this->versionFor($employeeId);

        return $version === null ? null : "directory/employees/{$employeeId}/photo?size=avatar&v={$version}";
    }

    private function versionFor(int $employeeId): int|string|null
    {
        $disk = Storage::disk('local');
        $profilePath = $this->profilePath($employeeId);
        if ($disk->exists($profilePath)) {
            return File::hash($disk->path($profilePath), 'sha256') ?: null;
        }
        $path = self::path($employeeId);

        return $disk->exists($path) ? (File::hash($disk->path($path), 'sha256') ?: null) : null;
    }

    public function response(Employee $employee, bool $avatar = false): StreamedResponse
    {
        $disk = Storage::disk('local');
        $profilePath = $this->profilePath($employee->id);
        $path = $disk->exists($profilePath) ? $profilePath : self::path($employee->id);
        abort_unless($disk->exists($path), 404);

        $headers = [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (! $avatar) {
            return $disk->response($path, null, $headers);
        }

        $version = $this->versionFor($employee->id);
        abort_if($version === null, 404);
        $jpeg = Cache::store('file')->remember(
            "employee-avatar-v1:{$employee->id}:{$version}",
            now()->addDays(7),
            fn (): string => $this->avatarJpeg($disk->path($path)),
        );

        return response()->stream(static function () use ($jpeg): void {
            echo $jpeg;
        }, 200, [...$headers, 'X-Semar-Avatar-Version' => (string) $version]);
    }

    private function avatarJpeg(string $path): string
    {
        $size = @getimagesize($path);
        abort_if(! $size || $size[0] * $size[1] > 20_000_000, 404);
        $bytes = file_get_contents($path);
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        abort_if($image === false, 404);
        $scale = min(1, 192 / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $thumbnail = imagescale($image, $width, $height);
        abort_if($thumbnail === false, 404);

        ob_start();
        try {
            $encoded = imagejpeg($thumbnail, null, 80);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $encoded || ! $jpeg) {
            throw new RuntimeException('Thumbnail foto profil gagal diproses.');
        }

        return $jpeg;
    }

    public function updateProfilePhoto(Employee $employee, UploadedFile $file): void
    {
        $bytes = $file->get();
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['attachment' => 'Foto tidak dapat dibaca. Pilih gambar JPG atau PNG lain.']);
        }

        $image = PhotoOrientation::apply($image, $bytes);
        $scale = min(1, 512 / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $thumbnail = imagecreatetruecolor($width, $height);
        imagefill($thumbnail, 0, 0, imagecolorallocate($thumbnail, 255, 255, 255));
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        $path = Storage::disk('local')->path($this->profilePath($employee->id));
        File::ensureDirectoryExists(dirname($path));
        ob_start();
        try {
            $encoded = imagejpeg($thumbnail, null, 85);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $encoded || ! $jpeg) {
            throw new RuntimeException('Foto profil gagal diproses.');
        }
        File::replace($path, $jpeg, 0640);
    }

    private function profilePath(int $employeeId): string
    {
        return 'employee-profile-photos/'.$employeeId.'.jpg';
    }
}
