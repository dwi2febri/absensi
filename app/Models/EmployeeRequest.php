<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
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
        return array_map(fn (array $file): array => [
            'name' => self::displayAttachmentName($file['name'], $file['path']),
            'size' => $file['size'] ?? null,
        ], $this->attachments ?? []);
    }

    protected function attachmentName(): Attribute
    {
        return Attribute::get(fn (?string $name): ?string => self::displayAttachmentName($name, $this->attachment_path));
    }

    public static function displayAttachmentName(?string $name, ?string $path): ?string
    {
        if ($name === null || ! preg_match('/^(?:ruang-hadir|semar)-upload-([a-f0-9]+)\.tmp$/iD', $name, $matches)) {
            return $name;
        }

        $extension = strtolower(pathinfo($path ?? '', PATHINFO_EXTENSION));
        $extension = in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'docx', 'doc', 'csv', 'txt', 'ppt', 'pptx'], true)
            ? $extension
            : 'tmp';

        return 'semar-upload-'.$matches[1].'.'.$extension;
    }

    public function fileForDownload(?int $index): ?array
    {
        if ($index === null) {
            return $this->attachment_path ? ['path' => $this->attachment_path, 'name' => $this->attachment_name] : null;
        }

        $file = $this->attachments[$index] ?? null;
        if ($file !== null) {
            $file['name'] = self::displayAttachmentName($file['name'], $file['path']);
        }

        return $file;
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'amount' => 'decimal:2', 'attachments' => 'array'];
    }
}
