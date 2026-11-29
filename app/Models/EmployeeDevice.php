<?php

namespace App\Models;

class EmployeeDevice extends Record
{
    protected $table = 'employee_devices';

    /** @param array{device_id: string, name: string, platform: string} $data */
    public static function register(Employee $employee, array $data): self
    {
        $device = self::firstOrCreate(['employee_id' => $employee->id, 'device_id' => $data['device_id']], [...$data, 'active' => true]);
        abort_unless($device->active, 403, 'Perangkat dicabut; hubungi Admin SDM.');

        return $device;
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
