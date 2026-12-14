<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeRequest extends Record
{
    protected $table = 'employee_requests';

    protected $hidden = ['attachment_path', 'attachments', 'employee', 'approver'];

    protected $appends = ['attachment_files'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function getAttachmentFilesAttribute(): array
    {
        return array_map(fn (array $file): array => ['name' => $file['name'], 'size' => $file['size']], $this->attachments ?? []);
    }

    public function fileForDownload(?int $index): ?array
    {
        return $index === null
            ? ($this->attachment_path ? ['path' => $this->attachment_path, 'name' => $this->attachment_name] : null)
            : ($this->attachments[$index] ?? null);
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'amount' => 'decimal:2', 'attachments' => 'array'];
    }
}
