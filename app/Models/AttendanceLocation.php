<?php

namespace App\Models;

class AttendanceLocation extends Record
{
    protected $table = 'attendance_locations';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'requires_review' => 'boolean', 'latitude' => 'float', 'longitude' => 'float', 'radius_m' => 'integer'];
    }
}
