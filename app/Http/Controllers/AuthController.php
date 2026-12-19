<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use App\Services\Access;
use App\Services\ApiError;
use App\Services\ApplicationSettings;
use App\Services\EmployeeSso;
use App\Services\FaceEnrollmentService;
use App\Services\FailedAccessAudit;
use App\Services\MobileProfile;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    public function show(Request $request): Response
    {
        $response = Inertia::render('Login', [
            'sessionNotice' => $request->boolean('refresh') ? 'Halaman login telah diperbarui. Silakan masuk kembali.' : null,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    public function login(Request $r, MobileProfile $profiles, FaceEnrollmentService $faces, ApplicationSettings $settings, EmployeeSso $sso): array|RedirectResponse
    {
        $mobile = $r->is('api/*');
        $data = $r->validate($mobile ? [
            'login' => 'required_without:email|string|max:255', 'email' => 'nullable|email', 'password' => 'required|string|max:128', 'device_name' => 'sometimes|string|max:100',
            'device' => 'sometimes|required|array:device_id,name,platform',
            'device.device_id' => 'required_with:device|string|max:100',
            'device.name' => 'required_with:device|string|max:100',
            'device.platform' => 'required_with:device|in:ios,android,web',
        ] : ['username' => 'required_without:email|string|max:255', 'email' => 'nullable|email', 'password' => 'required|string|max:128']);
        $useSso = $mobile && $sso->enabled();
        if ($useSso) {
            $employeeId = trim($data['login'] ?? '');
            $employee = Employee::where('simpeg_id', $employeeId)->first()
                ?? Employee::where('simpeg_id', 'api:'.$employeeId)->first();
            $user = $employee?->user_id ? User::find($employee->user_id) : null;
            if (! $employee?->active || ! $user?->active || $user->role !== 'pegawai') {
                FailedAccessAudit::login($r, $user, 'INVALID_CREDENTIALS', $data['device'] ?? []);
                ApiError::fail('INVALID_CREDENTIALS', 'ID pegawai atau kata sandi SSO tidak sesuai.', 401);
            }
            try {
                $sso->verify($employee->ssoEmployeeId(), $data['password']);
            } catch (HttpResponseException $exception) {
                FailedAccessAudit::login($r, $user, $exception->getResponse()->getData(true)['error']['code'], $data['device'] ?? []);
                throw $exception;
            }
        } elseif ($mobile && ! empty($data['login']) && ! filter_var($data['login'], FILTER_VALIDATE_EMAIL)) {
            $employee = Employee::where('nip', trim($data['login']))->first();
            $user = $employee?->user_id ? User::find($employee->user_id) : null;
        } elseif (! $mobile) {
            $identifier = trim($data['username'] ?? $data['email'] ?? '');
            $user = User::where(filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'username', $identifier)->first();
        } else {
            $user = User::where('email', trim($data['email'] ?? $data['login'] ?? ''))->first();
        }
        if (! $user || ! $user->active || (! $useSso && ! Hash::check($data['password'], $user->password))) {
            FailedAccessAudit::login($r, $user, 'INVALID_CREDENTIALS', $data['device'] ?? []);
            if ($mobile) {
                ApiError::fail('INVALID_CREDENTIALS', 'ID pegawai atau kata sandi tidak sesuai.', 401);
            }

            return back()->withErrors([$r->has('username') ? 'username' : 'email' => 'Username atau kata sandi tidak sesuai.']);
        }
        if ($r->is('api/*')) {
            $employee = $user->employee;
            if (! $employee?->active) {
                FailedAccessAudit::login($r, $user, 'EMPLOYEE_INACTIVE', $data['device'] ?? []);
                abort(403, 'Akun belum terhubung ke pegawai aktif.');
            }
            [$token, $profile] = DB::transaction(function () use ($data, $employee, $profiles, $settings, $user): array {
                $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
                abort_unless($employee->active && $employee->user_id === $user->id, 403, 'Akun belum terhubung ke pegawai aktif.');
                $profile = null;
                if (isset($data['device'])) {
                    EmployeeDevice::register($employee, $data['device']);
                    $profile = $profiles->forEmployee($employee, $user);
                }

                return [$settings->issueMobileToken($user, $data['device_name'] ?? 'iOS'), $profile];
            });
            $expires = $token->accessToken->expires_at;

            return [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer', 'expires_at' => $expires->toIso8601String(), 'user' => $user->only('id', 'name', 'email'),
                'onboarding' => $profile['onboarding'] ?? $faces->status($employee),
                'initial_password' => ! $useSso && (bool) $user->initial_password,
                ...($profile !== null ? ['profile' => $profile] : []),
            ];
        }
        if ($user->role === 'pegawai') {
            FailedAccessAudit::login($r, $user, 'EMPLOYEE_WEB_LOGIN');
            abort(403, 'Gunakan aplikasi mobile untuk akun pegawai.');
        }
        Auth::login($user);
        Access::audit($user, 'auth.login', (string) $user->id);
        $r->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $r): Response
    {
        if ($r->is('api/*')) {
            $r->user()->currentAccessToken()->delete();

            return response()->noContent();
        }
        Access::audit($r->user(), 'auth.logout', (string) $r->user()->id);
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login');
    }
}
