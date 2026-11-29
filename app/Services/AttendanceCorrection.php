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
        if (isset($details['session_id'])) {
            return $details;
        }
        $this->changes($employee, $date, $details, $session);

        return [
            'proposed_check_in' => $this->time($details['proposed_check_in'] ?? null)?->toIso8601String(),
            'proposed_check_out' => $this->time($details['proposed_check_out'] ?? null)?->toIso8601String(),
        ];
    }

    public function approve(User $actor, EmployeeRequest $request): void
    {
        $employee = Employee::query()->lockForUpdate()->findOrFail($request->employee_id);
        $details = $request->details;
        $date = substr((string) $request->start_date, 0, 10);
        $session = $this->session($employee, $date, $details);
        [$changes, $schedule] = $this->changes($employee, $date, $details, $session);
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

    private function session(Employee $employee, string $date, array $details): ?AttendanceSession
    {
        $sessions = AttendanceSession::where('employee_id', $employee->id)->where('work_date', $date)->lockForUpdate();

        return isset($details['session_id']) ? $sessions->findOrFail($details['session_id']) : $sessions->first();
    }

    private function changes(Employee $employee, string $date, array $details, ?AttendanceSession $session): array
    {
        $legacy = isset($details['session_id']);
        $proposedEntry = $this->time($details['proposed_check_in'] ?? null);
        $proposedExit = $this->time($details['proposed_check_out'] ?? null);
        if (! $proposedEntry && ! $proposedExit) {
            ApiError::fail('CLOCK_TIME_REQUIRED', 'Masukkan waktu Clock In atau Clock Out.');
        }
        if (! $legacy && (($proposedEntry && $session?->check_in_at) || ($proposedExit && $session?->check_out_at))) {
            ApiError::fail('CLOCK_ALREADY_RECORDED', 'Waktu yang diajukan sudah tercatat. Ajukan hanya waktu absensi yang kosong.', 409);
        }
        $entry = $proposedEntry ?? $session?->check_in_at;
        $exit = $proposedExit ?? ($legacy ? null : $session?->check_out_at);
        if (! $entry) {
            ApiError::fail('CLOCK_IN_REQUIRED', 'Clock In diperlukan jika belum ada catatan masuk pada tanggal ini.');
        }
        $schedule = $session?->schedule_snapshot;
        if (! $schedule) {
            $row = $this->calendar->range($employee, $date, $date)[0] ?? null;
            if (! $row) {
                ApiError::fail('SCHEDULE_NOT_FOUND', 'Tidak ada jadwal kerja pada tanggal presensi.');
            }
            $schedule = $this->calendar->snapshot($row);
        }
        $start = Carbon::parse($schedule['start']);
        $end = Carbon::parse($schedule['end']);
        if (($proposedEntry && ! $proposedEntry->between($start->subHours(4), $end->addHours(4)))
            || ($proposedExit && ! $proposedExit->between($start->subHours(4), $end->addHours(4)))
            || ($exit && $exit <= $entry)) {
            ApiError::fail('INVALID_CORRECTION', 'Waktu koreksi harus sesuai jadwal dan Clock Out harus setelah Clock In.');
        }
        if (! $legacy && ($proposedEntry?->isFuture() || $proposedExit?->isFuture())) {
            ApiError::fail('FUTURE_CLOCK_TIME', 'Waktu Clock In atau Clock Out belum terjadi.');
        }
        $late = max(0, (int) ceil($start->addMinutes($schedule['grace_minutes'])->diffInMinutes($entry, false)));

        return [[
            'check_in_at' => $entry, 'check_out_at' => $exit,
            'late_minutes' => $late, 'early_minutes' => $exit ? max(0, (int) ceil($exit->diffInMinutes($end, false))) : 0,
            'status' => $late ? 'terlambat' : 'hadir',
        ], $schedule];
    }

    private function time(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value, 'Asia/Jakarta')->utc();
    }
}
