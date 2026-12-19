<?php

namespace App\Services;

use App\Models\EmployeeDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FailedAccessAudit
{
    public const ACTIONS = ['auth.login_failed', 'attendance.location_device_failed', 'attendance.location_server_failed'];

    public const SERVER_CODES = ['GPS_MOCKED', 'GPS_INACCURATE', 'LOCATION_EXPIRED', 'LOCATION_NOT_ALLOWED', 'OUTSIDE_RADIUS'];

    public const DEVICE_CODES = ['GPS_TIMEOUT', 'GPS_UNAVAILABLE', 'GPS_INACCURATE', 'GPS_MOCKED', 'LOCATION_EXPIRED', 'LOCATION_PERMISSION_DENIED', 'LOCATION_DISABLED', 'LOCATION_INSECURE', 'OUTSIDE_RADIUS'];

    public static function login(Request $request, ?User $user, string $code, array $device = []): void
    {
        self::record($user, self::ACTIONS[0], $code, [
            'device_name' => $device['name'] ?? null,
            'platform' => $device['platform'] ?? ($request->is('api/*') ? null : 'web'),
            'browser' => $device === [] ? mb_scrub(mb_strcut($request->userAgent() ?? '', 0, 250)) : null,
        ]);
    }

    public static function location(Request $request, string $action, string $code, bool $deviceFailure = false): void
    {
        $user = $request->user();
        if (! $user?->employee?->active) {
            return;
        }

        $deviceId = $request->input('device_id');
        $device = is_string($deviceId) && strlen($deviceId) <= 100
            ? EmployeeDevice::where('employee_id', $user->employee->id)->where('device_id', $deviceId)->first(['name', 'platform'])
            : null;

        self::record($user, self::ACTIONS[$deviceFailure ? 1 : 2], $code, [
            'attendance_action' => $action,
            'device_name' => $device?->name,
            'platform' => $device?->platform,
            'browser' => $device === null ? mb_scrub(mb_strcut($request->userAgent() ?? '', 0, 250)) : null,
            'latitude' => self::number($request->input('latitude')),
            'longitude' => self::number($request->input('longitude')),
            'accuracy_m' => self::number($request->input('accuracy_m')),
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
