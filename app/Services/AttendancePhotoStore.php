<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AttendancePhotoStore
{
    public function store(int $eventId, string $capture): void
    {
        $bytes = base64_decode($capture, strict: true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (! $size || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $size[0] * $size[1] > 16777216) {
            ApiError::fail('FACE_PHOTO_INVALID', 'Foto absensi tidak dapat disimpan. Ambil ulang foto melalui kamera.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            ApiError::fail('FACE_PHOTO_INVALID', 'Foto absensi tidak dapat dibaca. Ambil ulang foto melalui kamera.');
        }
        $image = PhotoOrientation::apply($image, $bytes);
        $scale = min(1, 480 / max(imagesx($image), imagesy($image)));
        if ($scale < 1) {
            $image = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale))) ?: $image;
        }
        do {
            ob_start();
            try {
                $encoded = imagejpeg($image, null, 65);
                $jpeg = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (! $encoded || ! $jpeg) {
                ApiError::fail('FACE_PHOTO_INVALID', 'Foto absensi tidak dapat disimpan. Ambil ulang foto melalui kamera.');
            }
            if (strlen($jpeg) <= 48 * 1024) {
                break;
            }
            $resized = imagescale($image, max(1, (int) round(imagesx($image) * 0.8)), max(1, (int) round(imagesy($image) * 0.8)));
            if ($resized === false) {
                ApiError::fail('FACE_PHOTO_INVALID', 'Ukuran foto absensi tidak dapat diperkecil. Ambil ulang foto melalui kamera.');
            }
            $image = $resized;
        } while (true);
        DB::table('attendance_event_photos')->insert(['attendance_event_id' => $eventId, 'encrypted_photo' => Crypt::encryptString($jpeg)]);
    }

    public function read(int $eventId): ?string
    {
        $value = DB::table('attendance_event_photos')->where('attendance_event_id', $eventId)->whereNull('deleted_at')->value('encrypted_photo');
        try {
            return $value === null ? null : Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
}
