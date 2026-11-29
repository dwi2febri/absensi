<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class FaceVerificationProvider
{
    private function call(string $path, array $payload): array
    {
        $url = config('hadir.face_url');
        if (! $url || ! config('hadir.face_token')) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Provider verifikasi wajah belum dikonfigurasi.', 503);
        }
        try {
            $result = Http::withToken(config('hadir.face_token'))->connectTimeout(3)->timeout(20)->post(rtrim($url, '/').$path, $payload)->throw()->json();
        } catch (\Throwable $e) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Layanan verifikasi wajah tidak tersedia.', 503);
        }

        return is_array($result) ? $result : [];
    }

    public function enroll(Employee $employee, string $capture, object $challenge): array
    {
        $result = $this->call('/enroll', [
            'subject' => (string) $employee->id, 'capture' => $capture,
            'challenge' => $challenge->nonce, 'device_id' => $challenge->device_id, 'request_id' => $challenge->id,
        ]);
        if (($result['quality_passed'] ?? false) !== true || ! is_string($result['reference'] ?? null) || $result['reference'] === '' || strlen($result['reference']) > 255) {
            ApiError::fail('FACE_QUALITY_FAILED', 'Wajah belum terbaca dengan baik. Ulangi di tempat dengan pencahayaan cukup.');
        }
        if (($result['liveness_passed'] ?? false) !== true || ($result['challenge'] ?? null) !== $challenge->nonce) {
            ApiError::fail('LIVENESS_FAILED', 'Pemeriksaan wajah hidup gagal. Ulangi pendaftaran melalui kamera aplikasi.');
        }

        return ['reference' => $result['reference']];
    }

    public function verify(Employee $employee, object $challenge, string $capture): array
    {
        $enrollment = DB::table('face_enrollments')->where('employee_id', $employee->id)->first();
        if (! $enrollment) {
            ApiError::fail('FACE_NOT_ENROLLED', 'Daftarkan wajah melalui aplikasi terlebih dahulu.');
        }
        $result = $this->call('/verify', ['subject' => (string) $employee->id, 'reference' => $enrollment->provider_reference, 'capture' => $capture, 'challenge' => $challenge->nonce, 'device_id' => $challenge->device_id]);
        if (($result['liveness_passed'] ?? false) !== true) {
            ApiError::fail('LIVENESS_FAILED', 'Pemeriksaan liveness gagal.');
        }
        if (($result['matched'] ?? false) !== true) {
            ApiError::fail('FACE_MISMATCH', 'Wajah tidak cocok dengan pegawai.');
        }
        if (($result['challenge'] ?? null) !== $challenge->nonce) {
            ApiError::fail('LIVENESS_FAILED', 'Bukti wajah tidak terikat pada challenge.');
        }

        $face = ['matched' => true, 'liveness_passed' => true, 'reference' => $result['verification_id'] ?? null];
        $score = $result['similarity_percent'] ?? null;
        if ((is_int($score) || is_float($score)) && $score >= 0 && $score <= 100) {
            $face['similarity_percent'] = round($score, 1);
        }

        return $face;
    }
}
