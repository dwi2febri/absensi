<?php

namespace App\Models;

use Carbon\CarbonImmutable;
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

    /** @param Collection<int, AuditLog> $audits Corrections ordered newest first. */
    public function clockSource(Collection $audits, string $action, ?AttendanceEvent $event): ?string
    {
        $column = $action === 'check-in' ? 'check_in_at' : 'check_out_at';
        $time = $this->{$column};
        if ($time === null) {
            return null;
        }
        if ($event !== null) {
            return 'camera';
        }
        foreach ($audits as $audit) {
            $changes = $audit->getAttribute('changes');
            $after = $changes['after'][$column] ?? null;
            $before = $changes['before'][$column] ?? null;
            if ($after && CarbonImmutable::parse($after)->equalTo($time)
                && (! $before || ! CarbonImmutable::parse($before)->equalTo($time))) {
                return isset($changes['request_id']) ? 'request' : 'admin';
            }
        }

        return 'recorded';
    }
}
