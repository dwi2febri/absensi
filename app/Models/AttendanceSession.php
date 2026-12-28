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

    /** @param Collection<int, AuditLog> $audits Corrections ordered newest first, including their IDs. */
    public function adminCorrection(Collection $audits, string $action): ?AuditLog
    {
        $column = $action === 'check-in' ? 'check_in_at' : 'check_out_at';
        $cancelledIds = $audits->filter(fn (AuditLog $audit): bool => ($audit->getAttribute('changes')['cancel_clock'] ?? null) === $action)
            ->pluck('changes.cancelled_correction_id');
        foreach ($audits as $audit) {
            $changes = $audit->getAttribute('changes');
            if (($changes['source'] ?? null) === 'admin_cancel' || $cancelledIds->contains($audit->id)
                || ! array_key_exists($column, $changes['after'] ?? []) || ! array_key_exists($column, $changes['before'] ?? [])) {
                continue;
            }
            $after = $changes['after'][$column] ? CarbonImmutable::parse($changes['after'][$column]) : null;
            $before = $changes['before'][$column] ? CarbonImmutable::parse($changes['before'][$column]) : null;
            if ($after === null ? $before === null : $before !== null && $after->equalTo($before)) {
                continue;
            }

            $matches = $after === null ? $this->{$column} === null : $this->{$column}?->equalTo($after);

            return $matches && ($changes['source'] ?? 'admin') === 'admin' && ! isset($changes['request_id']) ? $audit : null;
        }

        return null;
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
                return ($changes['source'] ?? null) === 'admin_cancel'
                    ? ($changes['restored_source'] ?? 'recorded')
                    : (isset($changes['request_id']) ? 'request' : 'admin');
            }
        }

        return 'recorded';
    }
}
