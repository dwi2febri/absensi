<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Shift extends Record
{
    use SoftDeletes;

    protected $table = 'shifts';

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'daily_times' => 'array', 'assignment_only' => 'boolean'];
    }
}
