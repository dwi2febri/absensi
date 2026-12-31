<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ApnsProviderToken
{
    public function token(): string
    {
        return Cache::remember($this->cacheKey(), now()->addMinutes(40), function (): string {
            $path = config('services.apns.key_path');
            $keyId = trim((string) config('services.apns.key_id'));
            $teamId = trim((string) config('services.apns.team_id'));
            $resolved = $path ? realpath($path) : false;
            $privateDirectory = realpath(storage_path('app/private/apns'));
            $projectDirectory = realpath(base_path()) ?: base_path();
            $publicDirectory = realpath(public_path()) ?: public_path();
            $insideProject = $resolved && str_starts_with($resolved, $projectDirectory.DIRECTORY_SEPARATOR);
            $insidePrivateDirectory = $resolved && $privateDirectory
                && str_starts_with($resolved, $privateDirectory.DIRECTORY_SEPARATOR);
            if (! class_exists(JWT::class) || ! $resolved || ! is_readable($resolved) || ! $keyId || ! $teamId
                || ($insideProject && ! $insidePrivateDirectory)
                || str_starts_with($resolved, $publicDirectory.DIRECTORY_SEPARATOR)
                || str_starts_with($path, public_path().DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('APNs authentication is not configured.');
            }
            try {
                $private = file_get_contents($resolved);
                $key = openssl_pkey_get_private($private);
                $details = $key !== false ? openssl_pkey_get_details($key) : false;
                if (! $details || $details['type'] !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
                    throw new RuntimeException('APNs requires a P-256 signing key.');
                }

                return JWT::encode(['iss' => $teamId, 'iat' => now()->timestamp], $private, 'ES256', $keyId);
            } catch (Throwable) {
                throw new RuntimeException('APNs provider authentication failed.');
            }
        });
    }

    public function invalidate(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        $path = (string) config('services.apns.key_path', '');
        clearstatcache(true, $path);
        $fingerprint = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : '';

        return 'apns.provider.v2.'.hash('sha256', implode('|', [
            trim((string) config('services.apns.key_id')), trim((string) config('services.apns.team_id')),
            $path, $fingerprint, (string) config('services.apns.bundle_id'),
        ]));
    }
}
