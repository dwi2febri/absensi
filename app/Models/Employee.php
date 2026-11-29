<?php

namespace App\Models;

class Employee extends Record
{
    protected $table = 'employees';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'synced_at' => 'datetime'];
    }
}
