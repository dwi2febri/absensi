<?php

namespace App\Models;

use App\Services\ActivityNotifications;

class EmployeeDevice extends Record
{
    protected $table = 'employee_devices';

    /** @param array{device_id: string, name: string, platform: string} $data */
    public static function register(Employee $employee, array $data): self
    {
        $device = self::firstOrCreate(['employee_id' => $employee->id, 'device_id' => $data['device_id']], [...$data, 'active' => true]);
        abort_unless($device->active, 403, 'Perangkat dicabut; hubungi Admin SDM.');

        if ($device->wasRecentlyCreated && $employee->user_id && self::where('employee_id', $employee->id)->count() > 1) {
            app(ActivityNotifications::class)->send($employee->user_id, 'security.device_registered', 'Perangkat baru terdaftar', 'Perangkat baru terdaftar pada akun Anda. Periksa menu keamanan jika bukan Anda.', 'device', $device->id, 'device:'.$device->id);
        }

        return $device;
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
