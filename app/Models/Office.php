<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Office extends Record
{
    use SoftDeletes;

    protected $table = 'offices';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'source_data' => 'array'];
    }
}
