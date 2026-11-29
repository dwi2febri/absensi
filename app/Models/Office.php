<?php

namespace App\Models;

class Office extends Record
{
    protected $table = 'offices';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'source_data' => 'array'];
    }
}
