<?php

namespace App\Models;

class Document extends Record
{
    protected $table = 'documents';

    protected function casts(): array
    {
        return [];
    }
}
