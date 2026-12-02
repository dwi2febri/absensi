<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Http\UploadedFile;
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
        $disk = Storage::disk('local');
        $profilePath = $this->profilePath($employee);
        if ($disk->exists($profilePath)) {
            return File::hash($disk->path($profilePath), 'sha256') ?: null;
        }
        $path = self::path($employee->id);

        return $disk->exists($path) ? $disk->lastModified($path) : null;
    }

    public function response(Employee $employee): StreamedResponse
    {
        $disk = Storage::disk('local');
        $profilePath = $this->profilePath($employee);
        $path = $disk->exists($profilePath) ? $profilePath : self::path($employee->id);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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

        $path = Storage::disk('local')->path($this->profilePath($employee));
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

    private function profilePath(Employee $employee): string
    {
        return 'employee-profile-photos/'.$employee->id.'.jpg';
    }
}
