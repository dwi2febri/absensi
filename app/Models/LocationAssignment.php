<?php

namespace App\Models;

class LocationAssignment extends Record
{
    protected $table = 'employee_attendance_locations';

    protected function casts(): array
    {
        return ['allow_check_in' => 'boolean', 'allow_check_out' => 'boolean', 'is_primary' => 'boolean'];
    }
}
