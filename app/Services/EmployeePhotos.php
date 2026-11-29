<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeePhotos
{
    public static function path(int $employeeId): string
    {
        return 'employee-photos/'.$employeeId.'.jpg';
    }

    public function version(Employee $employee): ?int
    {
        $disk = Storage::disk('local');
        $path = self::path($employee->id);

        return $disk->exists($path) ? $disk->lastModified($path) : null;
    }

    public function response(Employee $employee): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = self::path($employee->id);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
