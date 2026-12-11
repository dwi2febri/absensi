<?php

namespace App\Services;

use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

class FacePhotoMatcher
{
    public function available(): bool
    {
        $python = config('hadir.face_photo_python');
        $models = config('hadir.face_photo_models');

        return is_string($python) && is_file($python) && is_string($models)
            && is_file($models.'/face_detection_yunet_2023mar.onnx')
            && is_file($models.'/face_recognition_sface_2021dec.onnx');
    }

    public function validateRegistration(string $jpeg): void
    {
        if (! $this->available()) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Pemeriksaan foto wajah sedang tidak tersedia. Coba lagi atau hubungi Admin SDM.', 503);
        }

        $result = $this->run(['capture' => base64_encode($jpeg)], 'validate-registration');
        if (($result['valid'] ?? null) === true) {
            return;
        }

        $message = match ($result['invalid'] ?? null) {
            'no_face' => 'Wajah tidak terdeteksi. Arahkan kamera ke wajah Anda dan ambil ulang foto.',
            'multiple_faces' => 'Lebih dari satu wajah terdeteksi. Pastikan hanya wajah Anda yang terlihat.',
            'face_too_small' => 'Wajah terlalu jauh dari kamera. Dekatkan wajah dan ambil ulang foto.',
            'invalid_image' => 'Foto tidak dapat dibaca. Ambil ulang foto melalui kamera.',
            default => null,
        };
        if ($message === null) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Pemeriksaan foto wajah sedang tidak tersedia. Coba lagi atau hubungi Admin SDM.', 503);
        }

        ApiError::fail('FACE_QUALITY_FAILED', $message);
    }

    public function verify(?string $reference, string $capture): array
    {
        if ($reference === null) {
            ApiError::fail('FACE_REFERENCE_INVALID', 'Foto pendaftaran tidak dapat dibaca. Daftarkan ulang foto wajah dari Profil.');
        }

        $result = $this->run(['reference' => base64_encode($reference), 'capture' => $capture]);

        if (($result['invalid'] ?? null) === 'reference') {
            ApiError::fail('FACE_REFERENCE_INVALID', 'Foto pendaftaran perlu diperbarui. Pastikan hanya satu wajah terlihat jelas.');
        }
        if (($result['invalid'] ?? null) === 'capture') {
            ApiError::fail('FACE_QUALITY_FAILED', 'Pastikan satu wajah terlihat jelas di kamera, lalu coba lagi.');
        }

        $score = $result['score'] ?? null;
        if ((! is_float($score) && ! is_int($score)) || ! is_finite($score)) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Mesin pencocokan wajah sedang tidak tersedia.', 503);
        }
        if ($score < 0.50) {
            ApiError::fail('FACE_MISMATCH', 'Wajah tidak cukup mirip dengan foto pendaftaran. Silakan coba lagi.');
        }

        return ['matched' => true, 'liveness_passed' => null, 'method' => 'photo_matching', 'similarity_percent' => round(min(1, $score) * 100, 1)];
    }

    /** @param array{reference?: string, capture: string} $payload */
    private function run(array $payload, ?string $mode = null): ?array
    {
        $command = [config('hadir.face_photo_python'), base_path('app/Services/match_face_photo.py'), config('hadir.face_photo_models')];
        if ($mode !== null) {
            $command[] = $mode;
        }

        $process = new Process($command);
        $process->setTimeout(15)->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
        try {
            $process->run();
        } catch (RuntimeException) {
            return null;
        }

        $result = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;

        return is_array($result) ? $result : null;
    }
}
