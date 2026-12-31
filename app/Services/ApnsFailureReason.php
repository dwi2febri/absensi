<?php

namespace App\Services;

class ApnsFailureReason
{
    private const REASONS = [
        'BadCollapseId', 'BadDeviceToken', 'BadExpirationDate', 'BadMessageId', 'BadPriority',
        'BadTopic', 'DeviceTokenNotForTopic', 'DuplicateHeaders', 'IdleTimeout', 'InvalidPushType',
        'MissingDeviceToken', 'MissingTopic', 'PayloadEmpty', 'TopicDisallowed', 'BadCertificate',
        'BadCertificateEnvironment', 'ExpiredProviderToken', 'Forbidden', 'InvalidProviderToken',
        'MissingProviderToken', 'BadEnvironmentKeyIdInToken', 'UnrelatedKeyIdInToken',
        'BadPath', 'MethodNotAllowed', 'ExpiredToken', 'Unregistered', 'PayloadTooLarge',
        'NonJsonResponse', 'MissingReason', 'UnknownReason',
        'TooManyProviderTokenUpdates', 'TooManyRequests', 'InternalServerError', 'ServiceUnavailable', 'Shutdown',
    ];

    public static function normalize(mixed $reason): string
    {
        if (! is_string($reason)) {
            return 'UnknownReason';
        }
        $reason = trim($reason);
        foreach (self::REASONS as $known) {
            if (strcasecmp($known, $reason) === 0) {
                return $known;
            }
        }
        if (preg_match('/\A[A-Z][A-Za-z]{2,47}\z/', $reason) && preg_match('/[a-z]/', $reason)) {
            return $reason;
        }

        return 'UnknownReason';
    }

    public static function code(int $status, mixed $reason): string
    {
        return 'APNsHTTP'.$status.':'.self::normalize($reason);
    }

    public static function safe(?string $code): ?string
    {
        if (in_array($code, ['RetriesExhausted', 'LocalSigningOrTransportFailure'], true) || preg_match('/\AAPNsHTTP[0-9]{3}\z/', $code ?? '')) {
            return $code;
        }
        if (preg_match('/\AAPNsHTTP([0-9]{3}):([A-Za-z]+)\z/', $code ?? '', $parts)
            && self::normalize($parts[2]) === $parts[2]) {
            return $code;
        }

        return null;
    }

    public static function hint(?string $code): ?string
    {
        $safe = self::safe($code);
        if ($safe === null) {
            return null;
        }

        return match (explode(':', $safe, 2)[1] ?? $safe) {
            'LocalSigningOrTransportFailure' => 'Periksa key P-256 privat, lokasi key, permission pengguna PHP, dan koneksi keluar HTTP/2.',
            'NonJsonResponse' => 'Respons bukan JSON APNs. Periksa proxy, firewall keluar, atau perantara koneksi server.',
            'MissingReason' => 'Respons JSON tidak menyertakan reason Apple. Jalankan push:diagnose untuk memeriksa koneksi.',
            'UnknownReason' => 'Apple atau perantara mengirim alasan yang belum dikenali. Jalankan push:diagnose.',
            'InvalidProviderToken' => 'Periksa kecocokan Key ID, Team ID, file .p8, status key Apple, dan waktu server.',
            'ExpiredProviderToken' => 'Autentikasi kedaluwarsa. Periksa sinkronisasi waktu server dan ulangi dengan token provider baru.',
            'BadEnvironmentKeyIdInToken', 'BadCertificateEnvironment' => 'Izin environment key tidak cocok. Sesuaikan key Apple dengan sandbox atau production perangkat.',
            'TopicDisallowed', 'Forbidden', 'BadTopic', 'DeviceTokenNotForTopic', 'MissingTopic' => 'Periksa Bundle ID dan izin topik APNs pada key serta aplikasi iOS.',
            'MissingProviderToken' => 'Apple tidak menerima header autentikasi provider.',
            'BadDeviceToken', 'Unregistered', 'ExpiredToken' => 'Token perangkat tidak berlaku. Buka aplikasi iOS dan daftarkan ulang token.',
            'TooManyProviderTokenUpdates' => 'Token provider terlalu sering diperbarui. Tunggu dan gunakan kembali token cache yang valid.',
            'APNsHTTP403' => 'Alasan Apple belum tersimpan pada pengiriman lama. Uji ulang satu pengiriman untuk melihat alasan spesifik.',
            'RetriesExhausted' => 'Percobaan antrean habis. Periksa log worker dan konfigurasi APNs.',
            default => 'Periksa konfigurasi APNs sesuai kode penolakan Apple.',
        };
    }
}
