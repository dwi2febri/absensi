<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class AttendanceRequestImport
{
    public const HEADERS = ['ID pengajuan', 'ID pegawai', 'Jenis pengajuan', 'Status', 'Tanggal absensi', 'Tanggal mulai', 'Tanggal selesai', 'Bagian koreksi', 'Jam clock in', 'Jam clock out', 'Alasan', 'Catatan admin', 'Diajukan pada', 'Ditinjau pada'];

    private const TYPES = ['ATTENDANCE_ERROR' => 'koreksi', 'ABSENSI' => 'koreksi', 'KOREKSI' => 'koreksi', 'CUTI' => 'cuti', 'SAKIT' => 'sakit', 'DINAS_LUAR' => 'izin', 'OVERNIGHT' => 'izin', 'IZIN' => 'izin'];

    private const STATUSES = ['APPROVED' => 'approved', 'DISETUJUI' => 'approved', 'REJECTED' => 'rejected', 'DITOLAK' => 'rejected', 'PENDING' => 'submitted', 'MENUNGGU' => 'submitted', 'SUBMITTED' => 'submitted'];

    private const EMPLOYEE_BATCH_SIZE = 150;

    private const OUTSIDE_OFFICE = 'Ada tanggal dengan penempatan di luar cakupan akses.';

    public function __construct(private AttendanceImport $reader, private WorkCalendarService $calendar, private AnnualLeaveService $leave) {}

    public function process(User $actor, UploadedFile $file, ?string $confirmedPlan, bool $reimportExisting = false): array
    {
        $summary = ['total' => 0, 'ready' => 0, 'reimported' => 0, 'attendance_changed' => 0, 'attendance_overwritten' => 0, 'by_type' => [], 'by_status' => [], 'skipped' => [], 'warnings' => [], 'issues' => []];
        $rows = $this->read($file, $summary);
        $process = function () use ($actor, $rows, $summary, $confirmedPlan, $reimportExisting): array {
            [$result, $plan, $fingerprint] = $this->plan($actor, $rows, $summary, $confirmedPlan !== null, $reimportExisting);
            if ($confirmedPlan !== null) {
                if (! hash_equals($confirmedPlan, $fingerprint)) {
                    throw ValidationException::withMessages(['file' => 'Data SEMAR berubah setelah pengecekan. Buat pratinjau baru.']);
                }
                $this->apply($actor, $plan, $result);
            }

            return [...$result, 'fingerprint' => $fingerprint];
        };

        return $confirmedPlan === null ? $process() : DB::transaction($process, 3);
    }

    private function read(UploadedFile $file, array &$summary): array
    {
        $sheet = $this->reader->excelRows($file->getPathname(), 32);
        $headers = array_map(fn ($value) => mb_strtolower(trim((string) $value)), $sheet->current() ?? []);
        $columns = [];
        foreach (self::HEADERS as $heading) {
            $key = mb_strtolower($heading);
            $indexes = array_keys($headers, $key, true);
            if (count($indexes) > 1 || ($indexes === [] && in_array($heading, ['ID pegawai', 'Jenis pengajuan', 'Status'], true))) {
                throw ValidationException::withMessages(['file' => 'Periksa kolom '.$heading.' pada file Excel.']);
            }
            $columns[$key] = $indexes[0] ?? null;
        }
        if ($columns['tanggal absensi'] === null && $columns['tanggal mulai'] === null) {
            throw ValidationException::withMessages(['file' => 'File harus memiliki kolom Tanggal absensi atau Tanggal mulai.']);
        }
        $rows = [];
        $seen = [];
        $sourceRow = 1;
        for ($sheet->next(); $sheet->valid(); $sheet->next()) {
            $sourceRow++;
            $raw = $sheet->current();
            $cells = array_map(fn (?int $index) => $index === null ? null : ($raw[$index] ?? null), $columns);
            if (! array_filter($cells, fn ($value) => trim((string) $value) !== '')) {
                continue;
            }
            $summary['total']++;
            $number = $sourceRow;
            $typeCode = strtoupper(str_replace([' ', '-'], '_', trim((string) $cells['jenis pengajuan'])));
            $status = self::STATUSES[strtoupper(trim((string) $cells['status']))] ?? null;
            $type = self::TYPES[$typeCode] ?? null;
            $id = mb_strtolower(trim((string) $cells['id pegawai']));
            if ($type === null || $status === null || $id === '') {
                $this->skip($summary, $number, 'Jenis, status, atau ID pegawai tidak valid.');

                continue;
            }
            $startValue = $type === 'koreksi'
                ? ($cells['tanggal absensi'] ?: $cells['tanggal mulai'])
                : ($cells['tanggal mulai'] ?: $cells['tanggal absensi']);
            $start = $this->date($startValue);
            $end = $this->date($cells['tanggal selesai'] ?: $startValue);
            if (! $start || ! $end || $end->lt($start) || $end->gt($start->addDays(365))
                || ($type === 'koreksi' && ! $start->eq($end))) {
                $this->skip($summary, $number, 'Tanggal atau periode pengajuan tidak valid.');

                continue;
            }
            $entry = $exit = null;
            $clockIssue = null;
            if ($type === 'koreksi') {
                $part = strtoupper(str_replace([' ', '-'], '_', trim((string) $cells['bagian koreksi'])));
                $allowEntry = in_array($part, ['', 'BOTH', 'CHECK_IN', 'CLOCK_IN'], true);
                $allowExit = in_array($part, ['', 'BOTH', 'CHECK_OUT', 'CLOCK_OUT'], true);
                $entry = $allowEntry ? $this->clock($start, $cells['jam clock in'], false) : null;
                $exit = $allowExit ? $this->clock($start, $cells['jam clock out'], true) : null;
                if ((! $allowEntry && ! $allowExit)
                    || ($allowEntry && $cells['jam clock in'] !== null && trim((string) $cells['jam clock in']) !== '' && ! $entry)
                    || ($allowExit && $cells['jam clock out'] !== null && trim((string) $cells['jam clock out']) !== '' && ! $exit)) {
                    $clockIssue = 'Bagian koreksi atau format jam tidak valid.';
                } elseif ($status !== 'rejected' && ! $entry && ! $exit) {
                    $clockIssue = 'Jam untuk bagian koreksi yang dipilih kosong.';
                } elseif ($entry && $exit && $exit->lte($entry)) {
                    $clockIssue = 'Clock Out di Excel tidak setelah Clock In.';
                }
            }
            $sourceId = trim((string) $cells['id pengajuan']);
            if ($sourceId !== '' && isset($seen[$sourceId])) {
                $this->skip($summary, $number, 'ID pengajuan duplikat dalam file.');

                continue;
            }
            if ($sourceId !== '') {
                $seen[$sourceId] = true;
            }
            $row = [
                'row' => $number, 'identifier' => $id, 'source_id' => $sourceId, 'source_type' => $typeCode,
                'type' => $type, 'status' => $status, 'start' => $start->toDateString(), 'end' => $end->toDateString(),
                'entry' => $entry?->toIso8601String(), 'exit' => $exit?->toIso8601String(),
                'clock_issue' => $clockIssue,
                'reason' => trim((string) $cells['alasan']) ?: 'Impor pengajuan '.$typeCode,
                'note' => trim((string) $cells['catatan admin']),
                'submitted_at' => $this->historyTime($cells['diajukan pada']),
                'reviewed_at' => $this->historyTime($cells['ditinjau pada']),
            ];
            if ($type === 'cuti' && $start->year < $end->year) {
                $this->warn($summary, $number, 'Cuti lintas tahun dibagi menurut tahun saldo cuti.');
                $rows[] = [...$row, 'end' => $start->endOfYear()->toDateString()];
                $row['start'] = $end->startOfYear()->toDateString();
                if ($sourceId !== '') {
                    $row['source_id'] = $sourceId.':'.$end->year;
                }
            }
            $rows[] = $row;
        }

        usort($rows, fn (array $left, array $right): int => [
            $left['reviewed_at'] ?? $left['submitted_at'] ?? '', $left['row'],
        ] <=> [
            $right['reviewed_at'] ?? $right['submitted_at'] ?? '', $right['row'],
        ]);

        return $rows;
    }

    private function plan(User $actor, array $rows, array $result, bool $lock, bool $reimportExisting): array
    {
        if ($rows === []) {
            return [$result, [], hash('sha256', '')];
        }
        $employeeIndex = [];
        foreach (Employee::query()->select('id', 'nip', 'simpeg_id')->cursor() as $employee) {
            foreach ([$employee->nip, $employee->simpeg_id, $employee->ssoEmployeeId()] as $value) {
                $key = mb_strtolower(trim((string) $value));
                if ($key !== '') {
                    $employeeIndex[$key] = array_key_exists($key, $employeeIndex) && $employeeIndex[$key] !== $employee->id ? null : $employee->id;
                }
            }
        }
        $byEmployee = [];
        foreach ($rows as $row) {
            $employeeId = $employeeIndex[$row['identifier']] ?? null;
            if ($employeeId === null) {
                $this->skip($result, $row['row'], 'ID pegawai tidak ditemukan atau ambigu.');

                continue;
            }
            $byEmployee[$employeeId][] = $row;
        }
        ksort($byEmployee, SORT_NUMERIC);
        $offices = DB::table('offices')->when(! Access::global($actor), fn ($query) => $query->whereIntegerInRaw('id', Access::officeIds($actor)))->pluck('name', 'id');
        $annualType = DB::table('leave_types')->find(AnnualLeaveService::ANNUAL_TYPE_ID);
        $plan = [];
        $hash = hash_init('sha256');
        foreach (array_chunk($byEmployee, self::EMPLOYEE_BATCH_SIZE, preserve_keys: true) as $batch) {
            foreach ($this->planBatch($actor, $batch, $offices, $annualType, $result, $lock, $reimportExisting) as $item) {
                hash_update($hash, serialize($item));
                if ($lock) {
                    $plan[] = $item;
                }
            }
        }
        usort($result['issues'], fn (array $left, array $right): int => $left['row'] <=> $right['row']);

        return [$result, $plan, hash_final($hash)];
    }

    /** @param array<int, list<array>> $byEmployee */
    private function planBatch(User $actor, array $byEmployee, Collection $offices, ?object $annualType, array &$result, bool $lock, bool $reimportExisting): iterable
    {
        $ids = array_keys($byEmployee);
        $staffQuery = Employee::whereIntegerInRaw('id', $ids)->orderBy('id');
        $staff = ($lock ? $staffQuery->lockForUpdate() : $staffQuery)->get(['id', 'office_id', 'nip', 'name', 'position'])->keyBy('id');
        $rows = array_merge(...array_values($byEmployee));
        $from = min(array_column($rows, 'start'));
        $to = max(array_column($rows, 'end'));
        $placements = DB::table('employee_assignments')->whereIntegerInRaw('employee_id', $ids)
            ->where('valid_from', '<=', $to)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $from))
            ->orderByDesc('valid_from')->orderByDesc('id')->get()->groupBy('employee_id');
        $requestQuery = EmployeeRequest::whereIntegerInRaw('employee_id', $ids)
            ->where(fn ($query) => $query->where(fn ($period) => $period->where('start_date', '<=', $to)->where('end_date', '>=', $from))
                ->orWhereNotNull('details->ruang_hadir_id'));
        $requests = ($lock ? $requestQuery->lockForUpdate() : $requestQuery)
            ->get(['id', 'employee_id', 'office_id', 'type', 'status', 'start_date', 'end_date', 'reason', 'details'])->groupBy('employee_id');
        $sessionsQuery = AttendanceSession::whereIntegerInRaw('employee_id', $ids)->whereBetween('work_date', [$from, $to]);
        $sessions = ($lock ? $sessionsQuery->lockForUpdate() : $sessionsQuery)->get([
            'employee_id', 'work_date', 'status', 'check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'employee_snapshot', 'schedule_snapshot',
        ]);
        $sessionsByDay = [];
        foreach ($sessions as $session) {
            $sessionsByDay[$session->employee_id][$session->work_date] = $session;
        }

        $daysByEmployee = [];
        foreach ($byEmployee as $id => $employeeRows) {
            $first = min(array_column($employeeRows, 'start'));
            $last = max(array_column($employeeRows, 'end'));
            $daysByEmployee[$id] = $first.'|'.$last;
        }
        $shareWindow = CarbonImmutable::parse($from)->addDays(62)->gte(CarbonImmutable::parse($to));
        $windows = collect($daysByEmployee)->groupBy(fn (string $period): string => $shareWindow ? $from.'|'.$to : $period, preserveKeys: true);
        $schedules = [];
        foreach ($windows as $period => $employees) {
            [$first, $last] = explode('|', $period);
            foreach ($this->calendar->ranges($staff->only($employees->keys()->all()), $first, $last, includeFlexible: false, useCurrentWeeklyFallback: true) as $id => $days) {
                $schedules[$id] = array_column($days, null, 'work_date');
            }
        }
        foreach ($byEmployee as $employeeId => $employeeRows) {
            $employee = $staff->get($employeeId);
            if (! $employee) {
                foreach ($employeeRows as $row) {
                    $this->skip($result, $row['row'], 'ID pegawai tidak ditemukan atau ambigu.');
                }

                continue;
            }
            $existing = $requests[$employeeId] ?? collect();
            foreach ($employeeRows as $row) {
                $officeId = $this->officeOn($employee, $placements[$employeeId] ?? collect(), $row['start']);
                if (! $offices->has($officeId)) {
                    $this->skip($result, $row['row'], 'Penempatan tidak ditemukan atau di luar cakupan akses.');

                    continue;
                }
                $identity = hash('sha256', serialize(array_diff_key($row, ['row' => true])));
                $duplicate = $existing->first(fn (EmployeeRequest $request) => $this->duplicates($request, $row, $identity));
                if ($duplicate && (! $reimportExisting || ! $duplicate->exists)) {
                    $this->skip($result, $row['row'], 'Pengajuan yang sama sudah tercatat.');

                    continue;
                }
                if ($duplicate && ! $offices->has($duplicate->office_id)) {
                    $this->skip($result, $row['row'], self::OUTSIDE_OFFICE);

                    continue;
                }
                if (! $duplicate && $row['type'] === 'cuti' && ! $annualType) {
                    $this->skip($result, $row['row'], 'Master cuti tahunan belum tersedia.');

                    continue;
                }
                $days = $schedules[$employeeId] ?? [];
                $details = $duplicate?->details ?? [];
                $refreshCorrection = $duplicate && $duplicate->type === 'koreksi' && $row['type'] === 'koreksi'
                    && $duplicate->start_date === $row['start'] && $duplicate->end_date === $row['end']
                    && ($duplicate->status === 'submitted' || ($duplicate->status === 'approved' && $row['status'] === 'approved'));
                $clockChanged = $refreshCorrection && (
                    ($row['entry'] !== null && ($details['proposed_check_in'] ?? null) !== $row['entry'])
                    || ($row['exit'] !== null && ($details['proposed_check_out'] ?? null) !== $row['exit'])
                );
                $reapply = ! $duplicate || ($refreshCorrection && $duplicate->status === 'approved'
                    && ($clockChanged || isset($details['import_attendance_issue'])));
                $attendance = $row['clock_issue'] ?? ($reapply
                    ? $this->attendancePlan($row, $employee, $offices, $placements[$employeeId] ?? collect(), $sessionsByDay[$employeeId] ?? [], $days)
                    : []);
                if ($attendance === self::OUTSIDE_OFFICE) {
                    $this->skip($result, $row['row'], self::OUTSIDE_OFFICE);

                    continue;
                }
                $attendanceIssue = null;
                if (is_string($attendance)) {
                    $attendanceIssue = $attendance;
                    $this->warn($result, $row['row'], $attendanceIssue);
                    $attendance = [];
                }
                $duration = $row['type'] === 'cuti'
                    ? $this->leaveDuration($row, $days, $existing)
                    : (int) CarbonImmutable::parse($row['start'])->diffInDays(CarbonImmutable::parse($row['end'])) + 1;
                if (! $duplicate && $duration === 0) {
                    $this->warn($result, $row['row'], 'Cuti tercatat tanpa tambahan potongan saldo karena jadwal kosong atau hari kerjanya sudah tercakup.');
                }
                $attributes = [
                    'employee_id' => $employeeId, 'office_id' => $officeId, 'approver_id' => $actor->id, 'type' => $row['type'],
                    'status' => $row['status'], 'start_date' => $row['start'], 'end_date' => $row['end'], 'duration' => $duration,
                    'reason' => $row['reason'],
                    ...($row['submitted_at'] ? ['created_at' => $row['submitted_at']] : []),
                    'details' => [
                        'import_source' => 'ruang_hadir', 'ruang_hadir_id' => $row['source_id'], 'ruang_hadir_type' => $row['source_type'],
                        'import_fingerprint' => $identity,
                        ...($attendanceIssue !== null ? ['import_attendance_issue' => $attendanceIssue] : []),
                        ...($row['type'] === 'cuti' && $annualType ? ['leave_type_id' => $annualType->id, 'leave_type_name' => $annualType->name] : []),
                        ...($row['type'] === 'koreksi' ? ['proposed_check_in' => $row['entry'], 'proposed_check_out' => $row['exit']] : []),
                    ],
                ];
                $before = null;
                $requestChanged = true;
                if ($duplicate) {
                    $before = hash('sha256', serialize($duplicate->only(['status', 'type', 'start_date', 'end_date', 'reason', 'details'])));
                    if ($refreshCorrection && $row['clock_issue'] === null) {
                        foreach (['entry' => 'proposed_check_in', 'exit' => 'proposed_check_out'] as $field => $key) {
                            if ($row[$field] !== null) {
                                $details[$key] = $row[$field];
                            }
                        }
                    }
                    if ($refreshCorrection && ($attendanceIssue !== null || ($reapply && $row['status'] === 'approved'))) {
                        if ($attendanceIssue !== null) {
                            $details['import_attendance_issue'] = $attendanceIssue;
                        } else {
                            unset($details['import_attendance_issue']);
                        }
                    }
                    $attributes = [
                        'reason' => $row['reason'] === 'Impor pengajuan '.$row['source_type'] ? $duplicate->reason : $row['reason'],
                        'details' => $details,
                    ];
                    $requestChanged = $attributes !== $duplicate->only(['reason', 'details']);
                    $result['reimported']++;
                } else {
                    $existing->push(new EmployeeRequest($attributes));
                }
                foreach ($attendance as $date => $change) {
                    $current = $sessionsByDay[$employeeId][$date] ?? null;
                    $sessionsByDay[$employeeId][$date] = ($current ? clone $current : new AttendanceSession)->fill($change['after']);
                }
                yield ['request' => $attributes, 'note' => $row['note'], 'reviewed_at' => $row['reviewed_at'], 'attendance' => $attendance,
                    'existing_id' => $duplicate?->id, 'before' => $before, 'request_changed' => $requestChanged];
                $result['ready']++;
                $result['attendance_changed'] += count($attendance);
                $result['attendance_overwritten'] += count(array_filter($attendance, fn (array $change): bool => $change['before'] !== null));
                $type = $duplicate?->type ?? $row['type'];
                $status = $duplicate?->status ?? $row['status'];
                $result['by_type'][$type] = ($result['by_type'][$type] ?? 0) + 1;
                $result['by_status'][$status] = ($result['by_status'][$status] ?? 0) + 1;
            }
        }
    }

    private function officeOn(Employee $employee, Collection $placements, string $date): int
    {
        return (int) ($placements->first(fn (object $placement) => $placement->valid_from <= $date && ($placement->valid_until === null || $placement->valid_until >= $date))?->office_id ?? $employee->office_id);
    }

    private function duplicates(EmployeeRequest $request, array $row, string $identity): bool
    {
        if ($row['source_id'] !== '') {
            return (string) ($request->details['ruang_hadir_id'] ?? '') === $row['source_id'];
        }

        return ($request->details['import_fingerprint'] ?? null) === $identity;
    }

    private function leaveDuration(array $row, array $days, Collection $existing): int
    {
        $approved = $existing->filter(fn (EmployeeRequest $request): bool => $request->type === 'cuti' && $request->status === 'approved'
            && (int) ($request->details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID) === AnnualLeaveService::ANNUAL_TYPE_ID);

        return count(array_filter(array_keys($days), fn (string $date): bool => $date >= $row['start'] && $date <= $row['end']
            && ! $approved->contains(fn (EmployeeRequest $request): bool => $request->start_date <= $date && $request->end_date >= $date)));
    }

    private function attendancePlan(array $row, Employee $employee, Collection $offices, Collection $placements, array $sessions, array $schedules): array|string
    {
        if ($row['status'] !== 'approved') {
            return [];
        }
        $changes = [];
        $today = today('Asia/Jakarta')->toDateString();
        for ($day = CarbonImmutable::parse($row['start']); $day->toDateString() <= $row['end']; $day = $day->addDay()) {
            $date = $day->toDateString();
            $session = $sessions[$date] ?? null;
            $schedule = $session?->schedule_snapshot ?: (isset($schedules[$date]) ? $this->calendar->snapshot($schedules[$date]) : ['work_date' => $date]);
            $dayOffice = (int) ($session?->employee_snapshot['office_id'] ?? $this->officeOn($employee, $placements, $date));
            if (! $offices->has($dayOffice)) {
                return self::OUTSIDE_OFFICE;
            }
            if ($row['type'] === 'koreksi') {
                $entry = $row['entry'] ? CarbonImmutable::parse($row['entry']) : $session?->check_in_at;
                $exit = $row['exit'] ? CarbonImmutable::parse($row['exit']) : $session?->check_out_at;
                if (($entry && $exit && $exit->lte($entry)) || $entry?->isFuture() || $exit?->isFuture()) {
                    return 'Jam koreksi bentrok dengan catatan SEMAR atau belum terjadi.';
                }
                [$late, $early] = isset($schedule['start'], $schedule['end']) ? AttendanceService::timingMinutes($schedule, $entry, $exit) : [0, 0];
                $status = in_array($session?->status, ['cuti', 'sakit', 'izin'], true) ? $session->status : ($late > 0 ? 'terlambat' : 'hadir');
                $values = [
                    'check_in_at' => $entry?->setTimezone(config('app.timezone'))->toDateTimeString(),
                    'check_out_at' => $exit?->setTimezone(config('app.timezone'))->toDateTimeString(),
                    'status' => $status, 'late_minutes' => $status === 'terlambat' ? $late : 0,
                    'early_minutes' => in_array($status, ['hadir', 'terlambat'], true) ? $early : 0,
                ];
            } else {
                if (! $session && ($date >= $today || ! isset($schedules[$date]))) {
                    continue;
                }
                $values = ['status' => $row['type'], 'late_minutes' => 0, 'early_minutes' => 0];
            }
            $fields = array_keys($values);
            $before = $session ? array_intersect_key($session->getAttributes(), $values) : null;
            if ($before !== null && collect($fields)->every(fn (string $key) => ($before[$key] ?? null) === $values[$key])) {
                continue;
            }
            $changes[$date] = [
                'before' => $before,
                'after' => $session ? $values : [
                    ...$values, 'employee_id' => $employee->id, 'work_date' => $date,
                    'schedule_snapshot' => [...$schedule, 'source' => 'request_import'],
                    'employee_snapshot' => ['name' => $employee->name, 'nip' => $employee->nip, 'office_id' => $dayOffice, 'office_name' => $offices[$dayOffice]],
                ],
            ];
        }

        return $changes;
    }

    private function apply(User $actor, array $plan, array $summary): void
    {
        foreach ($plan as $item) {
            if ($item['existing_id'] !== null) {
                if (! $item['request_changed'] && $item['attendance'] === []) {
                    continue;
                }
                $request = EmployeeRequest::findOrFail($item['existing_id']);
                if ($item['request_changed']) {
                    $request->update($item['request']);
                }
            } else {
                $request = $this->createRequest($actor, $item);
            }
            foreach ($item['attendance'] as $date => $change) {
                $session = AttendanceSession::updateOrCreate(['employee_id' => $request->employee_id, 'work_date' => $date], $change['after']);
                Access::audit($actor, 'attendance.correct', (string) $session->id, ['before' => $change['before'], 'after' => $change['after'], 'request_id' => $request->id, 'source' => 'request_import']);
            }
        }
        if ($plan !== []) {
            Access::audit($actor, 'request.import', 'employee_requests', array_intersect_key($summary, array_flip(['total', 'ready', 'reimported', 'attendance_changed', 'attendance_overwritten', 'by_type', 'by_status', 'skipped', 'warnings'])));
        }
    }

    private function createRequest(User $actor, array $item): EmployeeRequest
    {
        $data = $item['request'];
        $balance = $data['type'] === 'cuti' && $data['status'] === 'approved' && $data['duration'] > 0
            ? $this->leave->lockedBalance($data['employee_id'], (int) substr($data['start_date'], 0, 4))
            : null;
        $request = EmployeeRequest::create($data);
        if ($balance) {
            DB::table('leave_balances')->where('id', $balance->id)->update(['days' => max(0, $balance->days - $request->duration), 'updated_at' => now()]);
            DB::table('leave_ledger')->insert(['leave_balance_id' => $balance->id, 'employee_request_id' => $request->id, 'change' => -$request->duration, 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($request->status !== 'submitted') {
            DB::table('approval_actions')->insert(['employee_request_id' => $request->id, 'user_id' => $actor->id, 'decision' => $request->status, 'note' => $item['note'] ?: 'Diimpor dari Ruang Hadir.', 'created_at' => $item['reviewed_at'] ?? now(), 'updated_at' => now()]);
        }

        return $request;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ((is_int($value) || is_float($value)) && $value >= 1 && $value < 100000) {
            $value = Date::excelToDateTimeObject($value)->format('Y-m-d');
        }
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/D', trim($value), $parts)
            || (int) $parts[1] < 2020 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse(substr(trim($value), 0, 10), 'Asia/Jakarta');
    }

    private function clock(CarbonImmutable $day, mixed $value, bool $allowNextDay): ?CarbonImmutable
    {
        if (is_int($value) || is_float($value)) {
            if ($value < 0 || $value >= 100000) {
                return null;
            }
            $value = $value < 1 ? gmdate('H:i:s', (int) round($value * 86400)) : Date::excelToDateTimeObject($value)->format('Y-m-d H:i:s');
        }
        if (! is_string($value) || ! preg_match('/^(?:(\d{4}-\d{2}-\d{2})[T ])?([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.\d+)?)?$/D', trim($value), $parts)) {
            return null;
        }
        $date = $parts[1] ?: $day->toDateString();
        if ($date !== $day->toDateString() && (! $allowNextDay || $date !== $day->addDay()->toDateString())) {
            return null;
        }

        return CarbonImmutable::parse($date.' '.$parts[2].':'.$parts[3].':'.($parts[4] ?? '00'), 'Asia/Jakarta');
    }

    private function historyTime(mixed $value): ?string
    {
        $day = $this->date($value);
        $time = $day ? $this->clock($day, $value, false) : null;

        return $time?->setTimezone(config('app.timezone'))->toDateTimeString();
    }

    private function skip(array &$result, int $row, string $message): void
    {
        $result['skipped'][$message] = ($result['skipped'][$message] ?? 0) + 1;
        if (count($result['issues']) < 50) {
            $result['issues'][] = ['row' => $row, 'message' => $message, 'skipped' => true];
        }
    }

    private function warn(array &$result, int $row, string $message): void
    {
        $result['warnings'][$message] = ($result['warnings'][$message] ?? 0) + 1;
        if (count($result['issues']) < 50) {
            $result['issues'][] = ['row' => $row, 'message' => $message, 'skipped' => false];
        }
    }
}
