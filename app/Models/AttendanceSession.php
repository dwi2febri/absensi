<?php

namespace App\Models;

use Illuminate\Support\Collection;

class AttendanceSession extends Record
{
    protected $table = 'attendance_sessions';

    protected function casts(): array
    {
        return ['schedule_snapshot' => 'array', 'employee_snapshot' => 'array', 'check_in_at' => 'datetime', 'check_out_at' => 'datetime'];
    }

    /** @param Collection<int, AttendanceEvent> $events Events ordered by ID. */
    public function effectiveEvent(Collection $events, string $action): ?AttendanceEvent
    {
        $isEntry = $action === 'check-in';
        $time = $isEntry ? $this->check_in_at : $this->check_out_at;
        if ($time === null) {
            return null;
        }

        $matches = fn (AttendanceEvent $event): bool => $event->action === $action && $event->server_time->equalTo($time);

        return $isEntry ? $events->first($matches) : $events->last($matches);
    }
}
