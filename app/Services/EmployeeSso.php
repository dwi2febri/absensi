<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class EmployeeSso
{
    public function enabled(): bool
    {
        return (bool) config('services.employee_sso.enabled');
    }

    public function verify(string $employeeId, #[\SensitiveParameter] string $password): void
    {
        $url = config('services.employee_sso.url');
        $app = config('services.employee_sso.app');
        $key = config('services.employee_sso.token');
        $caBundle = config('services.employee_sso.ca_bundle');
        if (! str_starts_with((string) $url, 'https://') || blank($app) || blank($key)
            || (filled($caBundle) && ! is_readable($caBundle))) {
            ApiError::fail('SSO_UNAVAILABLE', 'Layanan login SSO belum dikonfigurasi. Hubungi Admin SDM.', 503);
        }

        try {
            $response = Http::acceptJson()->asJson()
                ->connectTimeout(4)->timeout(12)->withoutRedirecting()
                ->withOptions(['verify' => filled($caBundle) ? $caBundle : true])
                ->withHeaders(['App' => $app, 'X-App-Token' => $key])
                ->post(rtrim($url, '/').'/api/auth/login', ['id_peg' => $employeeId, 'password' => $password]);
        } catch (ConnectionException) {
            ApiError::fail('SSO_UNAVAILABLE', 'Layanan login SSO belum dapat dihubungi. Coba lagi nanti.', 503);
        }

        $apiStatus = $response->json('status');
        $status = $response->successful() && is_numeric($apiStatus) && (int) $apiStatus >= 400
            ? (int) $apiStatus : $response->status();
        if ($status === 401) {
            ApiError::fail('INVALID_CREDENTIALS', 'ID pegawai atau kata sandi SSO tidak sesuai.', 401);
        }
        if ($status === 429) {
            ApiError::fail('SSO_RATE_LIMITED', 'Terlalu banyak percobaan masuk. Coba lagi sebentar.', 429);
        }
        $token = $response->json('data.token');
        if (! $response->successful() || $status >= 400 || ! is_string($token) || strlen($token) < 10 || strlen($token) > 8192) {
            ApiError::fail('SSO_UNAVAILABLE', 'Layanan SSO belum dapat memproses login. Hubungi Admin SDM jika masalah berlanjut.', 503);
        }

        $verifiedId = $response->json('data.employee_id');
        if ($verifiedId !== null && (! is_string($verifiedId) || ! hash_equals($employeeId, trim($verifiedId)))) {
            ApiError::fail('INVALID_CREDENTIALS', 'Identitas akun SSO tidak sesuai dengan data pegawai.', 401);
        }
    }
}
