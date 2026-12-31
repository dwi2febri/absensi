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
        'TooManyProviderTokenUpdates', 'TooManyRequests', 'InternalServerError', 'ServiceUnavailable', 'Shutdown',
    ];

    public static function code(int $status, mixed $reason): string
    {
        return 'APNsHTTP'.$status.(is_string($reason) && in_array($reason, self::REASONS, true) ? ':'.$reason : '');
    }

    public static function safe(?string $code): ?string
    {
        if ($code === 'RetriesExhausted' || preg_match('/\AAPNsHTTP[0-9]{3}\z/', $code ?? '')) {
            return $code;
        }
        if (preg_match('/\AAPNsHTTP([0-9]{3}):([A-Za-z]+)\z/', $code ?? '', $parts)
            && in_array($parts[2], self::REASONS, true)) {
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
