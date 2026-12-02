<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class EmployeeSso
{
    public function enabled(): bool
    {
        return (bool) config('services.employee_sso.enabled');
    }

    public function verify(string $employeeId, #[\SensitiveParameter] string $password): void
    {
        $this->loginToken($employeeId, $password);
    }

    public function changePassword(string $employeeId, #[\SensitiveParameter] string $current, #[\SensitiveParameter] string $password): void
    {
        $token = $this->loginToken($employeeId, $current, changingPassword: true);
        $this->passwordRequest('change-password', ['old_password' => $current, 'new_password' => $password], $token);
    }

    public function sendOtp(string $email, bool $resend): ?string
    {
        return $this->passwordRequest($resend ? 'resend-otp' : 'forgot-password', ['email' => $email], responseToken: 'otp_token');
    }

    public function verifyOtp(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $code): string
    {
        return $this->passwordRequest('verify-otp', ['otp_token' => $token, 'otp_code' => $code], responseToken: 'reset_token');
    }

    public function resetPassword(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): void
    {
        $this->passwordRequest('reset-password', ['reset_token' => $token, 'new_password' => $password]);
    }

    public function resetPasswordByAdmin(string $employeeId): ?string
    {
        $response = $this->post('admin-reset-password', ['id_peg' => $employeeId]);
        $status = $this->status($response);
        $this->checkRateLimit($status);
        if (in_array($status, [400, 404, 422], true)) {
            ApiError::fail('SSO_RESET_REJECTED', 'SSO menolak reset untuk pegawai ini. Periksa akun dan tanggal lahir di SIMPEG.', 409);
        }
        if (! $response->successful() || ! in_array($response->json('status'), [200, '200'], true)) {
            ApiError::fail('SSO_UNAVAILABLE', 'SSO belum dapat mengonfirmasi reset. Periksa akses aplikasi di SSO sebelum mencoba lagi.', 503);
        }

        $password = $response->json('data.temporary_password') ?? $response->json('data.password');

        return is_string($password) && preg_match('/^[0-9]{6}$/D', $password) ? $password : null;
    }

    private function loginToken(string $employeeId, #[\SensitiveParameter] string $password, bool $changingPassword = false): string
    {
        $response = $this->post('login', ['id_peg' => $employeeId, 'password' => $password]);
        $status = $this->status($response);
        if ($status === 401) {
            ApiError::fail('INVALID_CREDENTIALS', $changingPassword ? 'Kata sandi saat ini tidak sesuai.' : 'ID pegawai atau kata sandi SSO tidak sesuai.', $changingPassword ? 422 : 401);
        }
        $this->checkRateLimit($status);
        $token = $this->token($response, 'token');
        if (! $response->successful() || $status >= 400 || $token === null) {
            ApiError::fail('SSO_UNAVAILABLE', 'Layanan SSO belum dapat memproses login. Hubungi Admin SDM jika masalah berlanjut.', 503);
        }
        $verifiedId = $response->json('data.employee_id');
        if ($verifiedId !== null && (! is_string($verifiedId) || ! hash_equals($employeeId, trim($verifiedId)))) {
            ApiError::fail('INVALID_CREDENTIALS', 'Identitas akun SSO tidak sesuai dengan data pegawai.', $changingPassword ? 422 : 401);
        }

        return $token;
    }

    /** @param array<string, string> $payload */
    private function passwordRequest(string $operation, #[\SensitiveParameter] array $payload, #[\SensitiveParameter] ?string $bearer = null, ?string $responseToken = null): ?string
    {
        if (! $this->enabled()) {
            ApiError::fail('SSO_UNAVAILABLE', 'Pemulihan kata sandi SSO belum tersedia. Hubungi Admin SDM.', 503);
        }
        $response = $this->post($operation, $payload, $bearer);
        $status = $this->status($response);
        $this->checkRateLimit($status);
        if (in_array($response->json('status'), [200, '200'], true) && $response->successful()) {
            if ($responseToken === null) {
                return null;
            }
            if (($token = $this->token($response, $responseToken)) !== null) {
                return $token;
            }
            if ($responseToken === 'otp_token') {
                return null;
            }
        }
        if (in_array($status, [400, 401, 404, 422], true)) {
            return match ($operation) {
                'forgot-password', 'resend-otp' => null,
                'verify-otp' => ApiError::fail('SSO_OTP_INVALID', 'Kode OTP tidak sesuai atau sudah kedaluwarsa.', 422),
                'reset-password' => ApiError::fail('SSO_PASSWORD_REJECTED', 'Sesi reset kedaluwarsa atau kata sandi ditolak oleh SSO. Periksa kata sandi atau mulai ulang.', 422),
                'change-password' => ApiError::fail('SSO_PASSWORD_REJECTED', 'SSO menolak kata sandi baru. Periksa kembali dan coba lagi.', 422),
            };
        }

        ApiError::fail('SSO_UNAVAILABLE', 'Layanan SSO belum dapat memproses permintaan kata sandi. Coba lagi nanti.', 503);
    }

    /** @param array<string, string> $payload */
    private function post(string $operation, #[\SensitiveParameter] array $payload, #[\SensitiveParameter] ?string $bearer = null): Response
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
            $client = Http::acceptJson()->asJson()
                ->connectTimeout(4)->timeout(12)->withoutRedirecting()
                ->withOptions(['verify' => filled($caBundle) ? $caBundle : true])
                ->withHeaders(['App' => $app, 'X-App-Token' => $key]);
            if ($bearer !== null) {
                $client->withToken($bearer);
            }

            return $client->post(rtrim($url, '/').'/api/auth/'.$operation, $payload);
        } catch (ConnectionException) {
            $message = match ($operation) {
                'admin-reset-password' => 'Hasil reset belum dapat dipastikan. Periksa status di SSO sebelum mengulang.',
                'change-password', 'reset-password' => 'Hasil perubahan belum dapat dipastikan. Coba masuk dengan kata sandi baru sebelum mengulang.',
                default => 'Layanan SSO belum dapat dihubungi. Coba lagi nanti.',
            };
            ApiError::fail('SSO_UNAVAILABLE', $message, 503);
        }
    }

    private function status(Response $response): int
    {
        $apiStatus = $response->json('status');

        return $response->successful() && is_numeric($apiStatus) && (int) $apiStatus >= 400
            ? (int) $apiStatus : $response->status();
    }

    private function checkRateLimit(int $status): void
    {
        if ($status === 429) {
            ApiError::fail('SSO_RATE_LIMITED', 'Terlalu banyak percobaan. Coba lagi sebentar.', 429);
        }
    }

    private function token(Response $response, string $key): ?string
    {
        $token = $response->json('data.'.$key);

        return is_string($token) && strlen($token) >= 10 && strlen($token) <= 8192 ? $token : null;
    }
}
