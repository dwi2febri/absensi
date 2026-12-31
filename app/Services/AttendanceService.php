<?php

namespace App\Services;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use Carbon\CarbonImmutable as Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class AttendanceService
{
    public const OVERNIGHT_POSITION = 'satpam';

    public const HISTORICAL_REGISTRATION_CUTOFF = '2026-10-31';

    public function __construct(private FaceVerificationProvider $faces, private FacePhotoMatcher $photoMatcher, private FaceEnrollmentService $enrollments, private AttendancePhotoStore $photos) {}

    public function schedule(Employee $employee, string $action): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $today = $now->toDateString();
        $yesterday = $now->subDay()->toDateString();
        $sessions = AttendanceSession::where('employee_id', $employee->id)
            ->whereBetween('work_date', [$yesterday, $today])->get()->keyBy('work_date');
        $currentSession = $sessions->get($today);
        $previous = $sessions->get($yesterday);
        $previousSnapshot = $previous?->schedule_snapshot;
        if ($this->hasOpenShift($previous) && $this->allowsOvernightCheckout($employee, $previousSnapshot)) {
            if ($now->lte(Carbon::instance($previous->check_in_at)->addHours(24))) {
                if ($action === 'check-in') {
                    ApiError::fail('PREVIOUS_SHIFT_OPEN', 'Clock Out dulu untuk menutup shift sebelumnya.');
                }

                return $previousSnapshot;
            }
            if ($action === 'check-out' && $currentSession?->check_in_at === null) {
                ApiError::fail('PREVIOUS_SHIFT_EXPIRED', 'Batas Clock Out 24 jam sudah lewat. Gunakan Pengajuan Koreksi Absensi.');
            }
        }
        if ($action === 'check-out' && ($previousSnapshot['overnight_checkout'] ?? null) === false
            && $this->hasOpenShift($previous) && $currentSession?->check_in_at === null) {
            ApiError::fail('PREVIOUS_SHIFT_OVERNIGHT_DISABLED', 'Clock Out lintas hari tidak aktif pada jadwal sebelumnya. Gunakan Pengajuan Koreksi Absensi.');
        }
        if ($currentSnapshot = $currentSession?->schedule_snapshot) {
            return $currentSnapshot;
        }
        if ($action === 'check-out' && ($previousSnapshot['overnight_checkout'] ?? null) !== false) {
            if (! empty($previousSnapshot['flexible'])) {
                if ($previous->check_in_at && $now->lte(Carbon::instance($previous->check_in_at)->addHours(24))
                    && ($previous->check_out_at === null || $previous->check_out_at->copy()->setTimezone('Asia/Jakarta')->toDateString() === $today)) {
                    return $previousSnapshot;
                }
            } elseif (isset($previousSnapshot['end'])) {
                $end = Carbon::parse($previousSnapshot['end']);
                if ($end->gte($now->startOfDay()) && $now->lte($end->addHours(4))) {
                    return $previousSnapshot;
                }
            }
        }
        $calendar = app(WorkCalendarService::class);
        $schedules = collect($calendar->range($employee, $yesterday, $today))->keyBy('work_date');
        $current = $schedules->has($today) ? $calendar->snapshot($schedules[$today]) : null;
        if ($current && $now->gte(Carbon::parse($current['start']))) {
            return $current;
        }
        if ($schedules->has($yesterday)) {
            $previous = $calendar->snapshot($schedules[$yesterday]);
            if ($now->lte(Carbon::parse($previous['end']))) {
                return $previous;
            }
        }
        if ($current) {
            return $current;
        }
        ApiError::fail('SCHEDULE_NOT_FOUND', 'Jadwal kerja belum tersedia untuk tanggal ini.');
    }

    /** @return array{work_date: string, check_in_at: string, expires_at: string}|null */
    public function activeOvernightShift(Employee $employee): ?array
    {
        $now = Carbon::now('Asia/Jakarta');
        $previous = AttendanceSession::where('employee_id', $employee->id)->where('work_date', $now->subDay()->toDateString())->first();
        if (! $this->hasOpenShift($previous) || ! $this->allowsOvernightCheckout($employee, $previous->schedule_snapshot)) {
            return null;
        }
        $expires = Carbon::instance($previous->check_in_at)->addHours(24);

        return $now->gt($expires) ? null : [
            'work_date' => $previous->work_date,
            'check_in_at' => $previous->check_in_at->toIso8601String(),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    private function allowsOvernightCheckout(Employee $employee, ?array $schedule): bool
    {
        return $schedule['overnight_checkout'] ?? (! empty($schedule['flexible'])
            && mb_strtolower(trim($employee->position ?? '')) === self::OVERNIGHT_POSITION);
    }

    private function hasOpenShift(?AttendanceSession $session): bool
    {
        return $session?->check_in_at !== null && $session->check_out_at === null;
    }

    public static function distance(float $lat, float $lon, float $targetLat, float $targetLon): float
    {
        $a = sin(deg2rad($targetLat - $lat) / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad($targetLat)) * sin(deg2rad($targetLon - $lon) / 2) ** 2;

        return 6371000 * 2 * asin(sqrt(min(1, $a)));
    }

    public static function lateMinutes(CarbonInterface $start, CarbonInterface $entry, int $graceMinutes = 0): int
    {
        $boundary = Carbon::instance($start)->startOfMinute()->addMinutes($graceMinutes);
        $clockIn = Carbon::instance($entry)->startOfMinute();

        return max(0, (int) $boundary->diffInMinutes($clockIn, false));
    }

    /** @return array{int, int} */
    public static function timingMinutes(array $schedule, ?CarbonInterface $entry, ?CarbonInterface $exit): array
    {
        if (! empty($schedule['flexible'])) {
            return [0, 0];
        }

        return [
            $entry ? self::lateMinutes(Carbon::parse($schedule['start']), $entry, (int) ($schedule['grace_minutes'] ?? 0)) : 0,
            $exit ? max(0, (int) ceil($exit->diffInMinutes(Carbon::parse($schedule['end']), false))) : 0,
        ];
    }

    public static function clockTimeFitsSchedule(array $schedule, CarbonInterface $time, ?CarbonInterface $entry = null): bool
    {
        if ($entry && ! empty($schedule['overnight_checkout'])) {
            return $time->gt($entry) && $time->lte(Carbon::instance($entry)->addHours(24));
        }

        $start = Carbon::parse($schedule['start']);
        $end = Carbon::parse($schedule['end']);
        if (empty($schedule['flexible'])) {
            return $time->between($start->subHours(4), $end->addHours(4));
        }
        if ($entry) {
            return $time->gt($entry) && $time->lte(Carbon::instance($entry)->addHours(24));
        }

        return $time->between($start, $end);
    }

    public function summary(Employee $employee, string $from, string $to): array
    {
        $dates = ['absent' => [], 'late_clock_in' => [], 'early_clock_out' => [], 'no_clock_in' => [], 'no_clock_out' => []];
        $now = Carbon::now('Asia/Jakarta');
        $today = $now->toDateString();
        $dayStatuses = [];
        $dayRequests = [];
        for ($day = Carbon::parse($from, 'Asia/Jakarta'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $dayStatuses[$day->toDateString()] = 'off_schedule';
        }

        $calendar = app(WorkCalendarService::class);
        $schedules = $calendar->ranges(collect([$employee]), $from, $to, useCurrentWeeklyFallback: true)->current();
        $lastRecordedDay = min($to, $today);
        $sessions = AttendanceSession::where('employee_id', $employee->id)->whereBetween('work_date', [$from, $lastRecordedDay])->get()->keyBy('work_date');
        $leaveTypes = DB::table('leave_types')->get(['id', 'name'])->keyBy('id')->all();
        $excused = EmployeeRequest::where('employee_id', $employee->id)->where('status', 'approved')
            ->whereIn('type', ['cuti', 'sakit', 'izin'])->where('start_date', '<=', $lastRecordedDay)->where('end_date', '>=', $from)
            ->orderByDesc('id')->get(['type', 'start_date', 'end_date', 'details', 'reason'])
            ->map(fn (EmployeeRequest $request): EmployeeRequest => AttendanceBreakdown::reportingRequest($request, $leaveTypes));
        foreach ($schedules as $schedule) {
            $date = $schedule['work_date'];
            $leave = $excused->first(fn (EmployeeRequest $request): bool => $request->start_date <= $date && $request->end_date >= $date);
            $metrics = self::workdayMetrics($employee, $schedule, $sessions->get($date), $leave?->type, $now, self::HISTORICAL_REGISTRATION_CUTOFF, AttendanceBreakdown::partialPermission($leave, $leaveTypes));
            $status = $dayStatuses[$date] = $metrics[0];
            if (in_array($status, ['cuti', 'sakit'], true)) {
                $request = $leave?->type === $status ? $leave : $excused->first(
                    fn (EmployeeRequest $request): bool => $request->type === $status && $request->start_date <= $date && $request->end_date >= $date,
                );
                if ($request !== null) {
                    $dayRequests[$date] = ['label' => $request->details['leave_type_name'] ?? null, 'reason' => $request->reason];
                }
            }
            foreach ($metrics as $metric) {
                if (isset($dates[$metric])) {
                    $dates[$metric][] = $date;
                }
            }
        }

        return ['data' => array_map('count', $dates), 'dates' => $dates, 'day_statuses' => $dayStatuses, 'day_requests' => $dayRequests];
    }

    /** @param array{work_date: string, end_time: string, start_time: string, flexible?: bool, overnight_checkout?: bool} $schedule
     * @return list<string>
     */
    public static function workdayMetrics(Employee $employee, array $schedule, ?AttendanceSession $session, ?string $approvedLeave, Carbon $now, ?string $latestRegistrationDate = null, ?string $permissionCode = null): array
    {
        $date = $schedule['work_date'];
        $today = $now->toDateString();
        if ($date > $today) {
            return ['unrecorded'];
        }

        $partialAttendance = $permissionCode !== null && ($session?->check_in_at || $session?->check_out_at);
        if (! $partialAttendance && in_array($session?->status, ['cuti', 'sakit', 'izin'], true)) {
            return [$session->status === 'cuti' && $approvedLeave === 'sakit' ? 'sakit' : $session->status];
        }
        if (! $partialAttendance && $approvedLeave !== null) {
            return [$approvedLeave];
        }
        if ($session && ($partialAttendance || $session->status !== 'alpha') && ($session->check_in_at || $session->check_out_at
            || ($session->schedule_snapshot['source'] ?? null) === 'import_presence')) {
            $scheduledShift = app(WorkCalendarService::class)->snapshot($schedule);
            [$late, $early] = self::timingMinutes($scheduledShift, $session->check_in_at, $session->check_out_at);
            $metrics = ['attendance_days'];
            if ($late > 0 && ! in_array($permissionCode, ['IDT', 'IDTBB'], true)) {
                $metrics[] = 'late_clock_in';
            }
            if ($early > 0 && ! in_array($permissionCode, ['IPC', 'IPCAB'], true)) {
                $metrics[] = 'early_clock_out';
            }
            if ($session->check_in_at === null && $session->check_out_at !== null) {
                $metrics[] = 'no_clock_in';
            }
            if ($session->check_in_at !== null && $session->check_out_at === null) {
                $deadline = ($scheduledShift['overnight_checkout'] ?? false)
                    ? Carbon::instance($session->check_in_at)->addHours(24)
                    : Carbon::parse($scheduledShift['end']);
                if ($now->gte($deadline)) {
                    $metrics[] = 'no_clock_out';
                }
            }

            return $metrics;
        }

        $registered = $employee->created_at?->setTimezone('Asia/Jakarta')->toDateString();
        if ($registered !== null && $latestRegistrationDate !== null) {
            $registered = min($registered, $latestRegistrationDate);
        }
        if ($date < $today && ($session?->status === 'alpha'
            || ($employee->active && ($registered === null || $registered <= $date) && empty($schedule['flexible'])))) {
            return ['absent'];
        }

        return ['unrecorded'];
    }

    public function matchLocation(Employee $employee, array $data, string $action): array
    {
        if ($data['is_mocked'] ?? false) {
            ApiError::fail('GPS_MOCKED', 'Lokasi simulasi tidak diizinkan. Nonaktifkan aplikasi lokasi palsu, lalu coba lagi.');
        }
        if (! is_numeric($data['accuracy_m']) || ! is_finite((float) $data['accuracy_m']) || $data['accuracy_m'] <= 0) {
            ApiError::fail('GPS_INACCURATE', 'Informasi akurasi GPS tidak valid. Perbarui lokasi lalu coba lagi.');
        }
        $age = Carbon::parse($data['captured_at'])->diffInSeconds(Carbon::now(), false);
        if ($age > config('hadir.gps_max_age') || $age < -10) {
            ApiError::fail('LOCATION_EXPIRED', 'Data GPS kedaluwarsa atau waktu perangkat tidak valid.');
        }
        $profile = app(EmployeeLocationService::class)->forEmployee($employee);
        $permission = $action === 'check-in' ? 'allow_check_in' : 'allow_check_out';
        $locations = collect($profile['locations'])->filter(fn ($entry) => $entry['permissions'][$permission])->map(fn ($entry) => $entry['location']);
        if ($locations->isEmpty()) {
            ApiError::fail('LOCATION_NOT_ALLOWED', 'Belum ada titik kantor atau lokasi tambahan yang aktif dan disetujui untuk absensi ini.');
        }
        $matches = [];
        foreach ($locations as $location) {
            $distance = self::distance($data['latitude'], $data['longitude'], $location->latitude, $location->longitude);
            if ($distance <= $location->radius_m) {
                $matches[] = ['location' => $location, 'distance' => $distance];
            }
        }
        if (! $matches) {
            ApiError::fail('OUTSIDE_RADIUS', 'Anda berada di luar radius seluruh lokasi yang diizinkan.');
        }
        usort($matches, fn ($a, $b) => $a['distance'] <=> $b['distance']);

        return $matches[0];
    }

    public function record(Employee $employee, array $data, string $action, int $tokenId): array
    {
        return DB::transaction(function () use ($employee, $data, $action, $tokenId) {
            DB::table('employees')->where('id', $employee->id)->lockForUpdate()->first();
            $challenge = DB::table('attendance_challenges')->where('id', $data['challenge_id'])->lockForUpdate()->first();
            if (! $challenge || $challenge->employee_id !== $employee->id || $challenge->token_id != $tokenId || $challenge->device_id !== $data['device_id'] || $challenge->action !== $action || $challenge->used_at || Carbon::parse($challenge->expires_at)->isPast()) {
                ApiError::fail('CHALLENGE_EXPIRED', 'Challenge tidak berlaku, telah dipakai, atau tidak cocok.');
            }
            $device = DB::table('employee_devices')->where('employee_id', $employee->id)->where('device_id', $data['device_id'])->where('active', true)->first();
            if (! $device) {
                ApiError::fail('DEVICE_NOT_ALLOWED', 'Perangkat tidak terdaftar atau dicabut.');
            }
            if (Carbon::parse($data['captured_at'])->lt(Carbon::parse($challenge->created_at)->subSeconds(10))) {
                ApiError::fail('LOCATION_EXPIRED', 'Perbarui GPS setelah membuka konfirmasi absensi, lalu coba lagi.');
            }
            $match = $this->matchLocation($employee, $data, $action);
            $schedule = $this->schedule($employee, $action);
            $session = AttendanceSession::where('employee_id', $employee->id)->where('work_date', $schedule['work_date'])->first();
            if ($action === 'check-out' && $session?->check_in_at !== null && config('hadir.same_checkout_location')) {
                $entry = AttendanceEvent::where('attendance_session_id', $session->id)->where('action', 'check-in')->orderBy('id')->first();
                if (! $entry || $entry->attendance_location_id !== $match['location']->id) {
                    ApiError::fail('LOCATION_NOT_ALLOWED', 'Clock Out memerlukan lokasi Clock In yang tercatat dan sama.');
                }
            }
            $usesPhoto = $this->enrollments->usesPhotoMatching($employee);
            $face = $usesPhoto
                ? $this->photoMatcher->verify($this->enrollments->registeredPhoto($employee), $data['face_capture'])
                : $this->faces->verify($employee, $challenge, $data['face_capture']);
            $now = Carbon::now('UTC');
            if ($session === null) {
                $session = AttendanceSession::create(['employee_id' => $employee->id, 'work_date' => $schedule['work_date'], 'status' => 'hadir', 'check_in_at' => null, 'schedule_snapshot' => $schedule, 'employee_snapshot' => ['name' => $employee->name, 'nip' => $employee->nip, 'office_id' => $employee->office_id, 'office_name' => DB::table('offices')->where('id', $employee->office_id)->value('name')]]);
            }
            if ($action === 'check-in' && $session->check_in_at === null) {
                [$late] = self::timingMinutes($schedule, $now, null);
                $session->update(['check_in_at' => $now, 'status' => $late ? 'terlambat' : 'hadir', 'late_minutes' => $late]);
            } elseif ($action === 'check-out') {
                [, $early] = self::timingMinutes($schedule, null, $now);
                $session->update(['check_out_at' => $now, 'early_minutes' => $early]);
            }
            $event = AttendanceEvent::create(['attendance_session_id' => $session->id, 'attendance_location_id' => $match['location']->id, 'action' => $action, 'server_time' => $now, 'location_snapshot' => $match['location']->only(['id', 'name', 'office_id', 'latitude', 'longitude', 'radius_m']), 'latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'accuracy_m' => $data['accuracy_m'], 'distance_m' => round($match['distance'], 2), 'face_result' => $face, 'device_id' => $data['device_id']]);
            if ($usesPhoto) {
                $this->photos->store($event->id, $data['face_capture']);
            }
            DB::table('attendance_challenges')->where('id', $challenge->id)->update(['used_at' => $now]);
            DB::table('face_verification_attempts')->insert(['employee_id' => $employee->id, 'challenge_id' => $challenge->id, 'outcome' => 'passed', 'created_at' => $now, 'updated_at' => $now]);

            if ($employee->user_id) {
                app(ActivityNotifications::class)->send($employee->user_id, 'attendance.'.$action, $action === 'check-in' ? 'Clock In berhasil' : 'Clock Out berhasil', 'Absensi berhasil dicatat. Buka riwayat kehadiran untuk melihat detail.', 'attendance', $event->id, 'attendance:'.$event->id);
            }

            return ['transaction_id' => $event->id, 'status' => $session->status, 'server_time' => $now->toIso8601String(), 'matched_location' => $event->location_snapshot, 'distance_m' => (float) $event->distance_m, 'attendance_session' => $session->toArray()];
        }, 3);
    }
}
