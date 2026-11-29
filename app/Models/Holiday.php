<?php

namespace App\Models;

class Holiday extends Record
{
    protected $table = 'holidays';

    protected function casts(): array
    {
        return [];
    }
}
