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
            $keyId = config('services.apns.key_id');
            $teamId = config('services.apns.team_id');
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
                return JWT::encode(['iss' => $teamId, 'iat' => now()->timestamp], file_get_contents($resolved), 'ES256', $keyId);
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
        return 'apns.provider.'.hash('sha256', implode('|', [config('services.apns.key_id', ''), config('services.apns.team_id', ''), config('services.apns.key_path', '')]));
    }
}
