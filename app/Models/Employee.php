<?php

namespace App\Models;

class Employee extends Record
{
    protected $table = 'employees';

    protected $hidden = ['birthday_month_day'];

    public function ssoEmployeeId(): string
    {
        return str_starts_with($this->simpeg_id, 'api:') ? substr($this->simpeg_id, 4) : $this->simpeg_id;
    }

    protected function casts(): array
    {
        return ['active' => 'boolean', 'synced_at' => 'datetime'];
    }
}
