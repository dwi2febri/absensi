<?php

namespace App\Services;

use App\Models\EmployeeDevice;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class FailedAccessAudit
{
    private const LOGIN = 'auth.login_failed';

    private const DEVICE = 'attendance.location_device_failed';

    private const LOCATION = 'attendance.location_server_failed';

    private const ATTENDANCE = 'attendance.failed';

    public const ACTIONS = [self::LOGIN, self::DEVICE, self::LOCATION, self::ATTENDANCE];

    private const GPS_FIELDS = ['latitude', 'longitude', 'accuracy_m', 'captured_at', 'is_mocked'];

    private const SERVER_LOCATION_CODES = ['GPS_MOCKED', 'GPS_INACCURATE', 'LOCATION_EXPIRED', 'LOCATION_NOT_ALLOWED', 'OUTSIDE_RADIUS', 'LOCATION_INPUT_INVALID'];

    public const DEVICE_CODES = ['GPS_TIMEOUT', 'GPS_UNAVAILABLE', 'GPS_INACCURATE', 'GPS_MOCKED', 'LOCATION_EXPIRED', 'LOCATION_PERMISSION_DENIED', 'LOCATION_DISABLED', 'LOCATION_INSECURE', 'OUTSIDE_RADIUS', 'LOCATION_NOT_ALLOWED', 'FACE_ENROLLMENT_REQUIRED', 'FACE_PROVIDER_UNAVAILABLE', 'FACE_CAPTURE_FAILED'];

    public static function recordFailure(Request $request, Response $response, ?Throwable $exception): void
    {
        if (! $request->isMethod('POST') || ($response->getStatusCode() < 400 && ! ($exception instanceof ValidationException || $exception instanceof TokenMismatchException))) {
            return;
        }

        $login = $request->is('login', 'api/v1/auth/login');
        $action = match (true) {
            $request->is('api/v1/attendance/check-in') => 'check-in',
            $request->is('api/v1/attendance/check-out') => 'check-out',
            $request->is('api/v1/attendance/challenges') => $request->input('action'),
            default => null,
        };
        if (! $login && ! in_array($action, ['check-in', 'check-out'], true)) {
            return;
        }

        $code = self::failureCode($response, $exception, $login, $request->is('api/v1/attendance/challenges'));
        if ($login) {
            self::login($request, $request->attributes->get('failed_login_user'), $request->attributes->get('failed_login_code', $code));

            return;
        }

        self::attendance($request, $action, $code);
    }

    private static function failureCode(Response $response, ?Throwable $exception, bool $login, bool $challenge): string
    {
        if ($exception instanceof ValidationException) {
            return match (true) {
                $login => 'LOGIN_INPUT_INVALID',
                (bool) array_intersect(self::GPS_FIELDS, array_keys($exception->errors())) => 'LOCATION_INPUT_INVALID',
                default => 'ATTENDANCE_INPUT_INVALID',
            };
        }

        if ($exception instanceof TokenMismatchException) {
            return 'SESSION_INVALID';
        }

        $code = $response instanceof JsonResponse ? ($response->getData(true)['error']['code'] ?? null) : null;
        if (is_string($code) && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $code)) {
            return $code;
        }

        return match ($response->getStatusCode()) {
            401, 419 => 'SESSION_INVALID',
            403 => $login ? 'LOGIN_DENIED' : ($challenge ? 'CHALLENGE_DENIED' : 'ATTENDANCE_DENIED'),
            429 => 'RATE_LIMITED',
            default => 'SERVER_ERROR',
        };
    }

    public static function login(Request $request, ?User $user, string $code): void
    {
        $name = $request->input('device.name', $request->input('device_name'));
        $platform = $request->input('device.platform');
        self::record($user, self::LOGIN, $code, [
            'device_name' => is_string($name) ? mb_scrub(mb_strcut($name, 0, 100)) : null,
            'platform' => in_array($platform, ['web', 'android', 'ios'], true) ? $platform : ($request->is('api/*') ? null : 'web'),
            'browser' => is_string($name) ? null : mb_scrub(mb_strcut($request->userAgent() ?? '', 0, 250)),
        ]);
    }

    public static function attendance(Request $request, string $action, string $code, bool $deviceFailure = false): void
    {
        $user = $request->user();
        $employee = $user?->employee;

        $deviceId = $request->input('device_id');
        $device = $employee && is_string($deviceId) && strlen($deviceId) <= 100
            ? EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $deviceId)->first(['name', 'platform'])
            : null;

        $source = match (true) {
            $deviceFailure => self::DEVICE,
            in_array($code, self::SERVER_LOCATION_CODES, true) => self::LOCATION,
            default => self::ATTENDANCE,
        };
        self::record($user, $source, $code, [
            'attendance_action' => $action,
            'device_name' => $device?->name,
            'platform' => $device?->platform,
            'browser' => $device === null ? mb_scrub(mb_strcut($request->userAgent() ?? '', 0, 250)) : null,
            'latitude' => self::number($user ? $request->input('latitude') : null),
            'longitude' => self::number($user ? $request->input('longitude') : null),
            'accuracy_m' => self::number($user ? $request->input('accuracy_m') : null),
        ]);
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function record(?User $user, string $action, string $code, array $details): void
    {
        rescue(fn () => DB::table('audit_logs')->insert([
            'user_id' => $user?->id,
            'action' => $action,
            'subject' => (string) ($user?->employee?->nip ?? $user?->id ?? ''),
            'changes' => json_encode(['code' => $code, ...$details], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
