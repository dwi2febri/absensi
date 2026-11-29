<?php

namespace App\Models;

class IdempotencyRecord extends Record
{
    protected $table = 'idempotency_records';

    protected function casts(): array
    {
        return ['response' => 'array'];
    }
}
