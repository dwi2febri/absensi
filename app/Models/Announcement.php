<?php

namespace App\Models;

class Announcement extends Record
{
    protected $table = 'announcements';

    protected function casts(): array
    {
        return [];
    }
}
