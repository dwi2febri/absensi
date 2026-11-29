<?php

namespace App\Models;

class AttendanceEvent extends Record
{
    protected $table = 'attendance_events';

    protected function casts(): array
    {
        return ['location_snapshot' => 'array', 'face_result' => 'array', 'server_time' => 'datetime'];
    }
}
