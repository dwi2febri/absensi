<?php

namespace App\Models;

class Shift extends Record
{
    protected $table = 'shifts';

    protected function casts(): array
    {
        return ['weekdays' => 'array'];
    }
}
