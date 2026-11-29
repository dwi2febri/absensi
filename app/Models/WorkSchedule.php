<?php

namespace App\Models;

class WorkSchedule extends Record
{
    protected $table = 'work_schedules';

    protected function casts(): array
    {
        return [];
    }
}
