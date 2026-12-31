<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class FcmAccessToken
{
    public function token(): string
    {
        $path = realpath((string) config('services.fcm.credentials_path'));
        $public = realpath(public_path());
        if (! $path || ! is_file($path) || ! is_readable($path) || filesize($path) > 65536
            || ($public && str_starts_with(str_replace('\\', '/', $path), rtrim(str_replace('\\', '/', $public), '/').'/'))) {
            throw new RuntimeException('FCM credentials are not configured in private storage.');
        }
        $project = (string) config('services.fcm.project_id');
        $cacheKey = 'fcm.oauth.'.hash('sha256', $project.'|'.hash_file('sha256', $path));
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached;
        }
        try {
            $credentials = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (($credentials['type'] ?? '') !== 'service_account' || ($credentials['project_id'] ?? '') !== $project
                || ! filter_var($credentials['client_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException;
            }
            $assertion = JWT::encode([
                'iss' => $credentials['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => now()->timestamp, 'exp' => now()->addHour()->timestamp,
            ], $credentials['private_key'], 'RS256');
            $response = Http::asForm()->connectTimeout(5)->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion,
            ]);
            $accessToken = $response->json('access_token');
            $expiresIn = (int) $response->json('expires_in');
            if (! $response->successful() || ! is_string($accessToken) || $accessToken === '' || $expiresIn < 120) {
                throw new RuntimeException;
            }
            Cache::put($cacheKey, $accessToken, min(3000, $expiresIn - 60));

            return $accessToken;
        } catch (Throwable) {
            throw new RuntimeException('FCM provider authentication failed.');
        }
    }
}
