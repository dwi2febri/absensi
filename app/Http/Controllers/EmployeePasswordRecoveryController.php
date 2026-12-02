<?php

namespace App\Http\Controllers;

use App\Services\ApiError;
use App\Services\EmployeeSso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class EmployeePasswordRecoveryController extends Controller
{
    public function send(Request $request, EmployeeSso $sso): JsonResponse
    {
        $data = $request->validate(['email' => 'required|string|email|max:254']);
        $this->limitEmail($data['email']);
        $token = $sso->sendOtp($data['email'], false);
        $id = Str::random(64);
        $this->store($this->key($id), ['email' => $data['email'], 'stage' => 'otp', 'token' => $token]);

        return response()->json(['recovery_id' => $id])->header('Cache-Control', 'no-store');
    }

    public function resend(Request $request, EmployeeSso $sso): JsonResponse
    {
        return $this->withRecovery($request, 'otp', function (string $key, array $state) use ($sso): void {
            $this->limitEmail($state['email']);
            $state['token'] = $sso->sendOtp($state['email'], true);
            $this->store($key, $state);
            RateLimiter::clear($key.':verify');
        });
    }

    public function verify(Request $request, EmployeeSso $sso): JsonResponse
    {
        $data = $request->validate(['otp_code' => 'required|string|regex:/^[0-9]{6}$/']);

        return $this->withRecovery($request, 'otp', function (string $key, array $state) use ($data, $sso): void {
            if (RateLimiter::tooManyAttempts($key.':verify', 5)) {
                ApiError::fail('SSO_OTP_LIMIT', 'Batas percobaan OTP tercapai. Kirim ulang kode OTP.', 429);
            }
            RateLimiter::hit($key.':verify', 600);
            if ($state['token'] === null) {
                ApiError::fail('SSO_OTP_INVALID', 'Kode OTP tidak sesuai atau sudah kedaluwarsa.', 422);
            }
            $this->store($key, ['email' => $state['email'], 'stage' => 'password', 'token' => $sso->verifyOtp($state['token'], $data['otp_code'])]);
            RateLimiter::clear($key.':verify');
        });
    }

    public function reset(Request $request, EmployeeSso $sso): JsonResponse
    {
        $data = $request->validate(['password' => 'required|string|min:12|max:128|confirmed']);

        return $this->withRecovery($request, 'password', function (string $key, array $state) use ($data, $sso): void {
            $sso->resetPassword($state['token'], $data['password']);
            Cache::forget($key);
        });
    }

    private function withRecovery(Request $request, string $stage, \Closure $action): JsonResponse
    {
        $data = $request->validate(['recovery_id' => 'required|string|size:64|alpha_num:ascii']);
        $key = $this->key($data['recovery_id']);
        $lock = Cache::lock($key.':lock', 20);
        if (! $lock->get()) {
            ApiError::fail('SSO_RECOVERY_BUSY', 'Permintaan sebelumnya masih diproses. Coba lagi sebentar.', 409);
        }
        try {
            $encrypted = Cache::get($key);
            $state = is_string($encrypted) ? Crypt::decrypt($encrypted) : null;
            if ($state === null || $state['stage'] !== $stage) {
                ApiError::fail('SSO_RECOVERY_EXPIRED', 'Sesi pemulihan berakhir. Mulai kembali dari alamat email.', 422);
            }
            $action($key, $state);
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    /** @param array{email: string, stage: string, token: ?string} $state */
    private function store(string $key, array $state): void
    {
        Cache::put($key, Crypt::encrypt($state), now()->addMinutes(10));
    }

    private function key(string $id): string
    {
        return 'employee-sso-recovery:'.hash('sha256', $id);
    }

    private function limitEmail(string $email): void
    {
        $key = 'employee-sso-otp:'.hash('sha256', mb_strtolower($email));
        if (RateLimiter::tooManyAttempts($key, 1)) {
            ApiError::fail('SSO_RATE_LIMITED', 'Tunggu '.RateLimiter::availableIn($key).' detik sebelum mengirim ulang OTP.', 429);
        }
        RateLimiter::hit($key, 60);
    }
}
