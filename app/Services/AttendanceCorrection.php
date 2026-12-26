<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Carbon\CarbonImmutable as Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceCorrection
{
    public function __construct(private WorkCalendarService $calendar) {}

    public function prepare(Employee $employee, string $date, array $details): array
    {
        $session = $this->session($employee, $date, $details);
        $date = $session?->work_date ?? $date;
        if (isset($details['session_id'])) {
            return $details;
        }
        $adjustment = $details['adjust_recorded_clock'] ?? null;
        $details = [
            'proposed_check_in' => $details['proposed_check_in'] ?? null,
            'proposed_check_out' => $details['proposed_check_out'] ?? null,
        ];
        if ($adjustment !== null) {
            $recorded = $adjustment === 'in' ? $session?->check_in_at : $session?->check_out_at;
            $marked = $adjustment === 'in'
                ? ($session?->status === 'terlambat' || $session?->late_minutes > 0)
                : $session?->early_minutes > 0;
            if (! $recorded || ! $marked) {
                ApiError::fail('CLOCK_ADJUSTMENT_UNAVAILABLE', 'Jam tersebut sudah tidak ditandai terlambat atau pulang awal.', 409);
            }
            $details['adjust_recorded_clock'] = $adjustment;
            $details['original_clock'] = $recorded->toIso8601String();
        }
        $this->changes($employee, $date, $details, $session);

        return [
            ...$details,
            'proposed_check_in' => $this->time($details['proposed_check_in'] ?? null)?->toIso8601String(),
            'proposed_check_out' => $this->time($details['proposed_check_out'] ?? null)?->toIso8601String(),
        ];
    }

    public function approve(User $actor, EmployeeRequest $request): void
    {
        $employee = Employee::query()->lockForUpdate()->findOrFail($request->employee_id);
        $details = $request->details ?? [];
        $date = substr((string) $request->start_date, 0, 10);
        $session = $this->session($employee, $date, $details);
        $date = $session?->work_date ?? $date;
        [$changes, $schedule] = $this->changes($employee, $date, $details, $session, fillMissingOnly: true);
        $before = $session?->only(array_keys($changes));
        if ($session) {
            $session->update($changes);
        } else {
            $session = AttendanceSession::create([
                ...$changes, 'employee_id' => $employee->id, 'work_date' => $date,
                'schedule_snapshot' => [...$schedule, 'source' => 'correction'],
                'employee_snapshot' => [
                    'name' => $employee->name, 'nip' => $employee->nip, 'office_id' => $request->office_id,
                    'office_name' => DB::table('offices')->where('id', $request->office_id)->value('name'),
                ],
            ]);
        }
        Access::audit($actor, 'attendance.correct', (string) $session->id, [
            'before' => $before, 'after' => $session->only(array_keys($changes)), 'request_id' => $request->id,
        ]);
    }

    public function checkApproval(EmployeeRequest $request): void
    {
        $employee = $request->employee;
        abort_unless($employee, 404);
        $date = substr($request->start_date, 0, 10);
        $details = $request->details ?? [];
        $session = $this->session($employee, $date, $details, lock: false);
        $date = $session?->work_date ?? $date;
        $this->changes($employee, $date, $details, $session, fillMissingOnly: true);
    }

    private function session(Employee $employee, string $date, array $details, bool $lock = true): ?AttendanceSession
    {
        $sessions = AttendanceSession::where('employee_id', $employee->id)->where('work_date', $date);
        if ($lock) {
            $sessions->lockForUpdate();
        }

        if (isset($details['session_id'])) {
            return $sessions->findOrFail($details['session_id']);
        }
        $session = $sessions->first();
        $exit = $this->time($details['proposed_check_out'] ?? null);
        if (! $exit || ! empty($details['proposed_check_in']) || isset($details['adjust_recorded_clock'])
            || $exit->setTimezone('Asia/Jakarta')->toDateString() !== $date
            || ($session?->check_in_at && $exit->gt($session->check_in_at))) {
            return $session;
        }
        $previous = AttendanceSession::where('employee_id', $employee->id)
            ->where('work_date', Carbon::parse($date, 'Asia/Jakarta')->subDay()->toDateString())
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $schedule = $previous?->schedule_snapshot ?? [];
        $overnight = $schedule['overnight_checkout'] ?? (! empty($schedule['flexible'])
            && mb_strtolower(trim($employee->position ?? '')) === AttendanceService::OVERNIGHT_POSITION);
        $previousOffice = $previous?->employee_snapshot['office_id'] ?? $employee->office_id;
        $currentOffice = $session?->employee_snapshot['office_id'] ?? $employee->office_id;
        if (! $previous?->check_in_at || ! $overnight || (int) $previousOffice !== (int) $currentOffice
            || ! AttendanceService::clockTimeFitsSchedule($schedule, $exit, $previous->check_in_at)) {
            return $session;
        }

        return $previous;
    }

    private function changes(Employee $employee, string $date, array $details, ?AttendanceSession $session, bool $fillMissingOnly = false): array
    {
        $legacy = isset($details['session_id']);
        $proposedEntry = $this->time($details['proposed_check_in'] ?? null);
        $proposedExit = $this->time($details['proposed_check_out'] ?? null);
        if (! $proposedEntry && ! $proposedExit) {
            ApiError::fail('CLOCK_TIME_REQUIRED', 'Masukkan waktu Clock In atau Clock Out.');
        }
        $adjustment = $details['adjust_recorded_clock'] ?? null;
        if ($adjustment !== null) {
            $recorded = $adjustment === 'in' ? $session?->check_in_at : $session?->check_out_at;
            $original = $this->time($details['original_clock'] ?? null);
            $validFields = $adjustment === 'in' ? $proposedEntry && ! $proposedExit : $proposedExit && ! $proposedEntry;
            if (! $validFields || ! $recorded || ! $original || ! $recorded->equalTo($original)) {
                ApiError::fail('CLOCK_ADJUSTMENT_UNAVAILABLE', 'Jam yang akan dikoreksi sudah berubah atau jenis koreksi tidak sesuai.', 409);
            }
        } elseif (! $legacy && (($proposedEntry && $session?->check_in_at) || ($proposedExit && $session?->check_out_at && ! $this->canCorrectOvernightExit($employee, $date, $session, $proposedExit)))) {
            if ($fillMissingOnly) {
                $proposedEntry = $session->check_in_at ? null : $proposedEntry;
                $proposedExit = $session->check_out_at && (! $proposedExit || ! $this->canCorrectOvernightExit($employee, $date, $session, $proposedExit)) ? null : $proposedExit;
            }
            if (! $fillMissingOnly || (! $proposedEntry && ! $proposedExit)) {
                ApiError::fail('CLOCK_ALREADY_RECORDED', $fillMissingOnly
                    ? 'Semua jam yang diajukan sudah tercatat.'
                    : 'Waktu yang diajukan sudah tercatat. Ajukan hanya waktu absensi yang kosong.', 409);
            }
        }
        $entry = $proposedEntry ?? $session?->check_in_at;
        $exit = $proposedExit ?? ($legacy ? null : $session?->check_out_at);
        $schedule = $session?->schedule_snapshot;
        if (! $schedule) {
            $row = $this->calendar->range($employee, $date, $date)[0] ?? null;
            if (! $row) {
                ApiError::fail('SCHEDULE_NOT_FOUND', 'Tidak ada jadwal kerja pada tanggal presensi.');
            }
            $schedule = $this->calendar->snapshot($row);
        }
        if (($proposedEntry && ! AttendanceService::clockTimeFitsSchedule($schedule, $proposedEntry))
            || ($proposedExit && ! AttendanceService::clockTimeFitsSchedule($schedule, $proposedExit, $entry))
            || ($entry && $exit && $exit <= $entry)) {
            ApiError::fail('INVALID_CORRECTION', 'Waktu koreksi harus sesuai jadwal dan Clock Out harus setelah Clock In.');
        }
        if (! $legacy && ($proposedEntry?->isFuture() || $proposedExit?->isFuture())) {
            ApiError::fail('FUTURE_CLOCK_TIME', 'Waktu Clock In atau Clock Out belum terjadi.');
        }
        [$late, $early] = AttendanceService::timingMinutes($schedule, $entry, $exit);

        return [[
            'check_in_at' => $entry, 'check_out_at' => $exit,
            'late_minutes' => $late, 'early_minutes' => $early,
            'status' => $late ? 'terlambat' : 'hadir',
        ], $schedule];
    }

    private function time(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value, 'Asia/Jakarta')->utc();
    }

    private function canCorrectOvernightExit(Employee $employee, string $date, AttendanceSession $session, Carbon $proposedExit): bool
    {
        $entry = $session->check_in_at;
        $recordedExit = $session->check_out_at;
        $schedule = $session->schedule_snapshot ?? [];
        $overnight = $schedule['overnight_checkout'] ?? (! empty($schedule['flexible']) && mb_strtolower(trim($employee->position ?? '')) === 'satpam');
        $nextDate = Carbon::parse($date, 'Asia/Jakarta')->addDay()->toDateString();
        if (! $overnight || ! $entry || ! $recordedExit
            || $proposedExit->setTimezone('Asia/Jakarta')->toDateString() !== $nextDate
            || ! $proposedExit->gt($entry)
            || ! AttendanceService::clockTimeFitsSchedule($schedule, $proposedExit, $entry)) {
            return false;
        }
        if ($recordedExit->lte($entry)) {
            return true;
        }
        if (! $proposedExit->lt($recordedExit)) {
            return false;
        }

        return AttendanceSession::where('employee_id', $employee->id)->where('work_date', $nextDate)
            ->whereBetween('check_in_at', [$recordedExit->copy()->startOfMinute(), $recordedExit->copy()->endOfMinute()])->exists();
    }
}
