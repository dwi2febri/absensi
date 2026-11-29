<?php

namespace App\Models;

class Branch extends Record
{
    protected $table = 'branches';

    protected function casts(): array
    {
        return [];
    }
}
