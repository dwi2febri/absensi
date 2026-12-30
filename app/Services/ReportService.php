<?php

namespace App\Services;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class ReportService
{
    public const RECAP_METRICS = ['work_days', 'attendance_days', 'absent', 'sakit', 'cuti', 'izin', 'unrecorded', 'late_clock_in', 'early_clock_out', 'no_clock_in', 'no_clock_out'];

    public function __construct(private WorkCalendarService $calendar) {}

    public function offices(User $user, array $filters): array
    {
        $query = Access::scope(Office::withTrashed(), $user, 'id');
        if (! empty($filters['branch_id'])) {
            if ((int) $filters['branch_id'] < 0) {
                $query->whereKey(abs((int) $filters['branch_id']))->whereIn('type', ['KP', 'KW']);
            } else {
                $query->where('branch_id', $filters['branch_id']);
            }
        }
        if (! empty($filters['office_id'])) {
            $query->where('id', $filters['office_id']);
        }

        return $query->pluck('id')->all();
    }

    public function sessions(User $user, array $filters): Builder
    {
        $query = AttendanceSession::whereIn('employee_snapshot->office_id', $this->offices($user, $filters))->whereBetween('work_date', [$filters['from'], $filters['to']]);
        if (! empty($filters['work_unit'])) {
            $query->whereIn('employee_id', Employee::where('work_unit', $filters['work_unit'])->select('id'));
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (trim($filters['q'] ?? '') !== '') {
            $search = '%'.trim($filters['q']).'%';
            $query->where(fn (Builder $matches) => $matches->where('employee_snapshot->name', 'like', $search)
                ->orWhereIn('employee_id', Employee::where('name', 'like', $search)->select('id')));
        }
        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (isset($filters['similarity_range'])) {
            $lower = (int) $filters['similarity_range'];
            $upper = $lower + 25;
            $query->where(function (Builder $matches) use ($lower, $upper): void {
                foreach (['check-in' => 'check_in_at', 'check-out' => 'check_out_at'] as $action => $column) {
                    $matches->orWhereExists(function (Query $event) use ($action, $column, $lower, $upper): void {
                        $event->selectRaw('1')->from('attendance_events as matched_event')
                            ->where('matched_event.id', '=', fn (Query $canonical) => $canonical->select('id')->from('attendance_events')
                                ->whereColumn('attendance_session_id', 'attendance_sessions.id')->where('action', $action)
                                ->whereColumn('server_time', 'attendance_sessions.'.$column)
                                ->orderBy('id', $action === 'check-in' ? 'asc' : 'desc')->limit(1))
                            ->whereNotNull('matched_event.face_result->similarity_percent')
                            ->where('matched_event.face_result->similarity_percent', '>=', $lower)
                            ->where('matched_event.face_result->similarity_percent', $upper === 100 ? '<=' : '<', $upper);
                    });
                }
            });
        }

        return $query;
    }

    public function paginateAttendance(User $user, array $filters): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 20;
        $first = ($page - 1) * $perPage;
        $total = 0;
        $rows = collect();
        foreach ($this->attendanceQueries($user, $filters) as $query) {
            $count = (clone $query)->count();
            if ($total + $count > $first && $rows->count() < $perPage) {
                $rows = $rows->concat($query->offset(max(0, $first - $total))->limit($perPage - $rows->count())
                    ->get()->map($this->attendanceRow(...)));
            }
            $total += $count;
        }

        $events = AttendanceEvent::whereIn('attendance_session_id', $rows->pluck('id')->filter())
            ->whereIn('action', ['check-in', 'check-out'])->orderBy('id')
            ->get(['attendance_session_id', 'action', 'server_time', 'face_result'])->groupBy('attendance_session_id');
        $audits = AuditLog::where('action', 'attendance.correct')->whereIn('subject', $rows->pluck('id')->filter()->map(fn ($id) => (string) $id))
            ->orderByDesc('id')->get(['subject', 'changes'])->groupBy('subject');
        foreach ($rows as $row) {
            foreach (['check-in' => 'check_in', 'check-out' => 'check_out'] as $action => $attribute) {
                $event = $row->effectiveEvent($events->get($row->id, collect()), $action);
                $score = $event?->face_result['similarity_percent'] ?? null;
                $row->{$attribute.'_similarity_percent'} = is_numeric($score) && $score >= 0 && $score <= 100 ? (float) $score : null;
                $row->{$attribute.'_source'} = $row->clockSource($audits->get((string) $row->id, collect()), $action, $event);
            }
        }

        return new LengthAwarePaginator($rows, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => request()->except('page'),
        ]);
    }

    public function attendanceRows(User $user, array $filters): LazyCollection
    {
        return LazyCollection::make(function () use ($user, $filters) {
            foreach ($this->attendanceQueries($user, $filters, descending: false) as $query) {
                yield from $query->cursor()->map($this->attendanceRow(...));
            }
        });
    }

    /** @return array<string, int> */
    public function attendanceSummary(User $user, array $filters): array
    {
        $rows = $this->attendanceRecap($user, $filters);

        return collect(['absent', 'late_clock_in', 'early_clock_out', 'no_clock_in', 'no_clock_out', 'sakit', 'cuti'])
            ->mapWithKeys(fn (string $key) => [$key => (int) $rows->sum($key)])->all();
    }

    public function paginateAttendanceRecap(User $user, array $filters): LengthAwarePaginator
    {
        $rows = $this->attendanceRecap($user, $filters);
        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator($rows->forPage($page, 50)->values(), $rows->count(), 50, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => request()->except('page'),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function attendanceRecap(User $user, array $filters, ?string $detailMetric = null): Collection
    {
        unset($filters['status'], $filters['similarity_range']);
        $officeIds = $this->offices($user, $filters);
        $offices = Office::withTrashed()->whereIntegerInRaw('id', $officeIds)->pluck('name', 'id');
        $from = $filters['from'];
        $to = $filters['to'];
        $breakdown = ($filters['view'] ?? null) === 'breakdown';
        $filterCode = $breakdown ? ($filters['breakdown_code'] ?? '') : '';
        $singleBreakdownCode = ($filters['breakdown_codes'] ?? null) === 'single';
        $latestRegistrationDate = $breakdown || ($filters['view'] ?? null) === 'recap' || $detailMetric !== null ? AttendanceService::HISTORICAL_REGISTRATION_CUTOFF : null;
        $breakdownDates = $breakdown ? array_map(fn ($day) => $day->toDateString(), iterator_to_array(CarbonPeriod::create($from, $to))) : [];
        $leaveTypesById = DB::table('leave_types')->get(['id', 'name', 'breakdown_code'])->keyBy('id')->all();
        $holidays = $breakdown ? DB::table('holidays')->whereBetween('date', [$from, $to])->pluck('date')->flip() : collect();
        $placements = DB::table('employee_assignments')->where('valid_from', '<=', $to)
            ->where(fn (Query $query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $from));
        $sessions = $this->sessions($user, $filters);
        $leaveCategories = ['cuti', 'sakit', 'izin'];
        $approved = EmployeeRequest::whereIntegerInRaw('office_id', $officeIds)->where('status', 'approved')
            ->whereIn('type', $leaveCategories)->where('start_date', '<=', $to)->where('end_date', '>=', $from);
        $staff = Employee::query()->select('id', 'office_id', 'active', 'name', 'nip', 'position', 'created_at')
            ->when($filters['work_unit'] ?? null, fn (Builder $query, string $unit) => $query->where('work_unit', $unit))
            ->when($breakdown, fn (Builder $query) => $query->addSelect('work_unit', 'job_level', 'phone', 'email'))
            ->when(trim($filters['q'] ?? ''), fn (Builder $query, string $search) => $query->whereLike('name', '%'.$search.'%'))
            ->when($filters['employee_id'] ?? null, fn (Builder $query, int $id) => $query->whereKey($id))
            ->where(function (Builder $query) use ($officeIds, $placements, $sessions, $approved): void {
                $query->where(fn (Builder $active) => $active->where('active', true)->where(fn (Builder $placed) => $placed
                    ->whereIntegerInRaw('office_id', $officeIds)
                    ->orWhereIn('id', (clone $placements)->whereIntegerInRaw('office_id', $officeIds)->select('employee_id'))))
                    ->orWhereIn('id', (clone $sessions)->select('employee_id'))
                    ->orWhereIn('id', (clone $approved)->select('employee_id'));
            });
        $now = CarbonImmutable::now('Asia/Jakarta');
        $today = $now->toDateString();
        $rows = collect();
        $staff->chunkById(150, function (Collection $employees) use ($rows, $offices, $placements, $sessions, $approved, $today, $now, $from, $to, $detailMetric, $breakdownDates, $holidays, $latestRegistrationDate, $leaveTypesById, $leaveCategories, $singleBreakdownCode, $filterCode): void {
            $employees = $employees->keyBy('id');
            $ids = $employees->keys()->all();
            $history = (clone $placements)->whereIntegerInRaw('employee_id', $ids)
                ->orderByDesc('valid_from')->orderByDesc('id')->get()->groupBy('employee_id');
            $sessionColumns = ['employee_id', 'work_date', 'status', 'check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'employee_snapshot', 'schedule_snapshot'];
            $leaveColumns = ['employee_id', 'type', 'start_date', 'end_date', 'details'];
            $dailySessions = (clone $sessions)->whereIntegerInRaw('employee_id', $ids)
                ->get($detailMetric === null ? $sessionColumns : ['id', ...$sessionColumns])
                ->groupBy('employee_id')->map(fn (Collection $days) => $days->keyBy('work_date'));
            $leaveByEmployee = (clone $approved)->whereIntegerInRaw('employee_id', $ids)
                ->orderByDesc('id')->get($detailMetric === null && $breakdownDates === [] ? $leaveColumns : ['id', ...$leaveColumns])
                ->map(fn (EmployeeRequest $request): EmployeeRequest => AttendanceBreakdown::reportingRequest($request, $leaveTypesById))->groupBy('employee_id');
            foreach ($this->calendar->ranges($employees, $from, $to, useCurrentWeeklyFallback: true) as $id => $schedule) {
                $employee = $employees[$id];
                $officeName = $offices->get($employee->office_id);
                $employeeHistory = $history[$id] ?? collect();
                $employeeSessions = $dailySessions[$id] ?? collect();
                $employeeLeave = $leaveByEmployee[$id] ?? collect();
                $counts = array_fill_keys(self::RECAP_METRICS, 0);
                $recapDays = [];
                $dailyCodes = [];
                $encounteredCodes = [];
                $scheduledDates = [];
                foreach ($schedule as $day) {
                    $date = $day['work_date'];
                    if ($breakdownDates !== []) {
                        $scheduledDates[$date] = true;
                    }
                    $session = $employeeSessions->get($date);
                    $placement = $employeeHistory->first(fn (object $item): bool => $item->valid_from <= $date && ($item->valid_until === null || $item->valid_until >= $date));
                    $officeId = $placement?->office_id ?? $session?->employee_snapshot['office_id'] ?? $employee->office_id;
                    if (! $offices->has($officeId)) {
                        continue;
                    }
                    $officeName = $offices[$officeId];
                    $counts['work_days']++;
                    $leave = $date <= $today ? $employeeLeave->first(fn (EmployeeRequest $item): bool => $item->start_date <= $date && $item->end_date >= $date) : null;
                    $permissionCode = AttendanceBreakdown::partialPermission($leave, $leaveTypesById);
                    $metrics = AttendanceService::workdayMetrics($employee, $day, $session, $leave?->type, $now, $latestRegistrationDate, $permissionCode);
                    foreach ($metrics as $metric) {
                        $counts[$metric]++;
                    }
                    if ($breakdownDates !== [] && $metrics[0] !== 'unrecorded') {
                        $status = $metrics[0];
                        if (in_array($status, $leaveCategories, true)) {
                            $request = $leave?->type === $status ? $leave : $employeeLeave->first(
                                fn (EmployeeRequest $item): bool => $item->type === $status && $item->start_date <= $date && $item->end_date >= $date
                            );
                            $code = AttendanceBreakdown::requestCode($status, $request, $leaveTypesById);
                            if ($code !== null) {
                                $dailyCodes[$date] = $code;
                                $encounteredCodes[$code] = true;
                            }
                        } else {
                            $codes = array_map(fn (string $metric): string => AttendanceBreakdown::CODES[$metric], $metrics);
                            if ($permissionCode !== null && $status === 'attendance_days') {
                                $permission = AttendanceBreakdown::requestCode($leave->type, $leave, $leaveTypesById);
                                if ($permission !== null) {
                                    $codes[] = $permission;
                                }
                            }
                            $encounteredCodes += array_fill_keys($codes, true);
                            $dailyCodes[$date] = $singleBreakdownCode ? $codes[0] : implode('/', $codes);
                        }
                    }
                    if ($detailMetric !== null && ($detailMetric === 'work_days' || in_array($detailMetric, $metrics, true))) {
                        $status = $metrics[0];
                        $request = $leave?->type === $status ? $leave : $employeeLeave->first(
                            fn (EmployeeRequest $item): bool => $item->type === $status && $item->start_date <= $date && $item->end_date >= $date
                        );
                        [$late, $early] = $status === 'attendance_days' && $session
                            ? AttendanceService::timingMinutes($this->calendar->snapshot($day), $session->check_in_at, $session->check_out_at)
                            : [0, 0];
                        if (in_array($permissionCode, ['IDT', 'IDTBB'], true)) {
                            $late = 0;
                        }
                        if (in_array($permissionCode, ['IPC', 'IPCAB'], true)) {
                            $early = 0;
                        }
                        $recapDays[] = [
                            'date' => $date, 'office' => $officeName, 'status' => $status,
                            'session_id' => $session?->id, 'check_in_at' => $session?->check_in_at, 'check_out_at' => $session?->check_out_at,
                            'late_minutes' => $late, 'early_minutes' => $early,
                            'request' => $request ? [
                                'id' => $request->id, 'type' => $request->type, 'label' => $request->details['leave_type_name'] ?? null,
                                'start_date' => $request->start_date, 'end_date' => $request->end_date,
                            ] : null,
                        ];
                    }
                }
                if ($officeName === null && $employeeSessions->isEmpty() && $employeeLeave->isEmpty()) {
                    continue;
                }
                $breakdown = [];
                if ($breakdownDates !== []) {
                    $counts += ['days_off' => 0, 'holidays' => 0];
                    foreach ($breakdownDates as $date) {
                        if (isset($scheduledDates[$date])) {
                            continue;
                        }
                        $session = $employeeSessions->get($date);
                        $placement = $employeeHistory->first(fn (object $item): bool => $item->valid_from <= $date && ($item->valid_until === null || $item->valid_until >= $date));
                        $officeId = $placement?->office_id ?? $session?->employee_snapshot['office_id'] ?? $employee->office_id;
                        if (! $offices->has($officeId)) {
                            continue;
                        }
                        $metric = $holidays->has($date) ? 'holidays' : 'days_off';
                        $counts[$metric]++;
                        if ($date <= $today && in_array($session?->status, ['hadir', 'terlambat'], true)
                            && ($session->check_in_at || $session->check_out_at || ($session->schedule_snapshot['source'] ?? null) === 'import_presence')) {
                            $dailyCodes[$date] = AttendanceBreakdown::CODES['attendance_days'];
                            $encounteredCodes['H'] = true;
                        }
                    }
                    if (count($dailyCodes) < count($breakdownDates)) {
                        $encounteredCodes['-'] = true;
                    }
                    $breakdown = ['work_unit' => $employee->work_unit, 'position' => $employee->position, 'job_level' => $employee->job_level,
                        'employee_status' => $employee->active ? 'Aktif' : 'Nonaktif', 'phone' => $employee->phone, 'email' => $employee->email, 'daily_codes' => $dailyCodes];
                }
                if ($filterCode !== '' && ! isset($encounteredCodes[$filterCode])) {
                    continue;
                }
                $rows->push(['employee_id' => $id, 'name' => $employee->name, 'nip' => $employee->nip,
                    'office_name' => $officeName ?? $employeeSessions->first()?->employee_snapshot['office_name'] ?? '-', ...$counts,
                    ...$breakdown,
                    ...($detailMetric !== null ? ['days' => $recapDays] : [])]);
            }
        }, column: 'id');

        return $rows->sortBy([['name', 'asc'], ['employee_id', 'asc']])->values();
    }

    private function approvedAbsencesOn(string $date, ?array $weekly, array $officeIds, array $filters): Builder
    {
        return EmployeeRequest::query()->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
            ->whereIn('employee_requests.office_id', $officeIds)
            ->when($filters['work_unit'] ?? null, fn ($query, $unit) => $query->where('employees.work_unit', $unit))
            ->when(trim($filters['q'] ?? ''), fn ($query, $search) => $query->where('employees.name', 'like', '%'.$search.'%'))
            ->where('employee_requests.status', 'approved')
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->when($filters['employee_id'] ?? null, fn ($query, $id) => $query->where('employee_requests.employee_id', $id))
            ->when($weekly === null, fn ($query) => $query->where(fn ($scheduled) => $scheduled
                ->whereExists(DB::table('work_schedules')->whereColumn('employee_id', 'employee_requests.employee_id')->where('work_date', $date))
                ->orWhereExists($this->calendar->customSchedulesOn($date, 'employee_requests.employee_id'))
                ->orWhere(fn ($imported) => $imported->where('employee_requests.details->import_source', 'ruang_hadir')
                    ->whereExists(DB::table('attendance_sessions')->whereColumn('employee_id', 'employee_requests.employee_id')
                        ->whereColumn('status', 'employee_requests.type')->where('work_date', $date)))));
    }

    public function attendanceExceeds(User $user, array $filters, int $limit): bool
    {
        foreach ($this->attendanceQueries($user, $filters) as $query) {
            $limit -= $query->count();
            if ($limit < 0) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<Query> */
    private function attendanceQueries(User $user, array $filters, bool $descending = true): iterable
    {
        $sessions = $this->sessions($user, $filters);
        $status = $filters['status'] ?? null;
        $lastClosedDay = min($filters['to'], today('Asia/Jakarta')->subDay()->toDateString());
        $direction = $descending ? 'desc' : 'asc';
        $sessionRows = $sessions->select('id', 'employee_id', 'work_date', 'status', 'check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'employee_snapshot', 'schedule_snapshot')
            ->selectRaw('NULL AS employee_name, NULL AS nip, NULL AS office_name')->toBase();
        if (isset($filters['similarity_range']) || ($status && $status !== 'alpha') || $lastClosedDay < $filters['from']) {
            yield $sessionRows->orderBy('work_date', $direction)->orderBy('id', $direction);

            return;
        }

        $manualDates = DB::table('work_schedules')->whereBetween('work_date', [$filters['from'], $lastClosedDay])->distinct()->pluck('work_date')->flip();
        $hasCustom = $this->calendar->customSchedulesBetween($filters['from'], $lastClosedDay)->exists();
        $alphaDates = [];
        foreach ($this->calendar->workingDates($filters['from'], $lastClosedDay) as $date => $weekly) {
            if ($weekly !== null || $manualDates->has($date) || $hasCustom) {
                $alphaDates[$date] = $weekly !== null;
            }
        }
        $officeIds = $this->offices($user, $filters);
        $dates = $sessionRows->clone()->select('work_date')->distinct()->pluck('work_date')->merge(array_keys($alphaDates))->unique();
        $dates = $descending ? $dates->sortDesc() : $dates->sort();
        $flexibleRules = $this->calendar->flexibleRulesByDate($filters['from'], $lastClosedDay);
        foreach ($dates as $date) {
            $rows = $sessionRows->clone()->where('work_date', $date);
            if (array_key_exists($date, $alphaDates)) {
                $rows->unionAll($this->alphaRows($date, $alphaDates[$date], $officeIds, array_keys($flexibleRules[$date]), $filters['employee_id'] ?? null, $filters['q'] ?? null, $filters['work_unit'] ?? null));
            }

            yield DB::query()->fromSub($rows, 'attendance_rows')->orderBy('id', $direction)->orderBy('employee_id');
        }
    }

    private function alphaRows(string $date, bool $weekly, array $officeIds, array $flexiblePositions, ?int $employeeId, ?string $search = null, ?string $workUnit = null): Query
    {
        $weekday = CarbonImmutable::parse($date, 'Asia/Jakarta')->isoWeekday();
        $flexibleCustom = $this->calendar->customSchedulesOn($date, 'employees.id')
            ->where("shifts.daily_times->{$weekday}->flexible", true);
        $placement = DB::table('employee_assignments')->select('office_id')->whereColumn('employee_id', 'employees.id')
            ->where('valid_from', '<=', $date)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))
            ->orderByDesc('valid_from')->orderByDesc('id')->limit(1);
        $dayEnd = CarbonImmutable::parse($date, 'Asia/Jakarta')->addDay()->utc();
        $staff = Employee::query()->select('employees.id', 'name', 'nip', 'office_id')->selectSub($placement, 'historical_office_id')
            ->when($workUnit, fn ($query, $unit) => $query->where('employees.work_unit', $unit))
            ->where('active', true)->where(fn ($query) => $query->whereNull('created_at')->orWhere('created_at', '<', $dayEnd))
            ->when($employeeId, fn ($query) => $query->whereKey($employeeId))
            ->when(trim($search ?? ''), fn ($query, $name) => $query->where('employees.name', 'like', '%'.$name.'%'))
            ->when($flexiblePositions, fn ($query) => $query->where(fn ($scheduled) => $scheduled
                ->whereNotIn(DB::raw("LOWER(TRIM(COALESCE(employees.position, '')))"), $flexiblePositions)
                ->orWhereExists($this->calendar->customSchedulesOn($date, 'employees.id'))))
            ->when(! $weekly, fn ($query) => $query->where(fn ($scheduled) => $scheduled
                ->whereExists(DB::table('work_schedules')->whereColumn('employee_id', 'employees.id')->where('work_date', $date))
                ->orWhereExists($this->calendar->customSchedulesOn($date, 'employees.id'))))
            ->whereNotExists($flexibleCustom)
            ->whereNotExists(AttendanceSession::whereColumn('employee_id', 'employees.id')->where('work_date', $date)->toBase())
            ->whereNotExists(EmployeeRequest::whereColumn('employee_id', 'employees.id')->whereIn('type', ['cuti', 'sakit', 'izin'])
                ->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->toBase());

        return DB::query()->fromSub($staff->toBase(), 'staff')
            ->join('offices', 'offices.id', '=', DB::raw('COALESCE(staff.historical_office_id, staff.office_id)'))
            ->whereIn('offices.id', $officeIds)
            ->where(fn ($query) => $query->whereNotNull('staff.historical_office_id')
                ->orWhereNotExists(DB::table('employee_assignments')->whereColumn('employee_id', 'staff.id')))
            ->selectRaw("NULL AS id, staff.id AS employee_id, ? AS work_date, 'alpha' AS status, NULL AS check_in_at, NULL AS check_out_at,
                NULL AS late_minutes, NULL AS early_minutes, NULL AS employee_snapshot, NULL AS schedule_snapshot, staff.name AS employee_name, staff.nip, offices.name AS office_name", [$date]);
    }

    private function attendanceRow(object $row): AttendanceSession
    {
        $attributes = (array) $row;
        if ($row->status === 'alpha') {
            $attributes['employee_snapshot'] = json_encode(['name' => $row->employee_name, 'nip' => $row->nip, 'office_name' => $row->office_name]);
        }
        unset($attributes['employee_name'], $attributes['nip'], $attributes['office_name']);

        return (new AttendanceSession)->newFromBuilder($attributes);
    }

    public function dashboard(User $user, array $filters): array
    {
        $ids = $this->offices($user, $filters);
        $date = $filters['from'];
        $employees = Employee::whereIn('office_id', $ids)->where('active', true)->get();
        $sessions = $this->sessions($user, $filters)->get();
        $absences = EmployeeRequest::whereIn('office_id', $ids)->whereIn('type', ['cuti', 'sakit', 'izin'])->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->get();
        $presentIds = $sessions->pluck('employee_id')->unique();
        $absentIds = $absences->pluck('employee_id')->unique()->diff($presentIds);
        $pending = EmployeeRequest::whereIn('office_id', $ids)->where('status', 'submitted')->selectRaw('type, COUNT(*) as total')->groupBy('type')->pluck('total', 'type');
        $rows = Office::whereIn('id', $ids)->whereIn('type', ['KP', 'KW', 'KC'])->get()->map(function ($office) use ($employees, $sessions, $absences, $ids) {
            $officeIds = $office->type === 'KC' ? Office::whereIn('id', $ids)->where('branch_id', $office->branch_id)->pluck('id') : collect([$office->id]);
            $staff = $employees->whereIn('office_id', $officeIds);
            $late = $sessions->where('status', 'terlambat')->whereNotNull('check_in_at')
                ->filter(fn ($session) => in_array($session->employee_snapshot['office_id'], $officeIds->all()))
                ->pluck('employee_id')->unique()->count();
            $attended = $sessions->filter(fn ($s) => in_array($s->employee_snapshot['office_id'], $officeIds->all()))->pluck('employee_id')->unique();
            $leave = $absences->whereIn('employee_id', $staff->pluck('id'))->pluck('employee_id')->unique()->diff($attended);

            return ['id' => $office->id, 'name' => $office->name, 'total' => $staff->count(), 'present' => $attended->count(), 'late' => $late, 'leave' => $leave->count(), 'missing' => $staff->pluck('id')->diff($attended)->diff($leave)->count()];
        });

        return ['total' => $employees->count(), 'present' => $presentIds->count(), 'late' => $sessions->where('status', 'terlambat')->count(), 'leave' => $absentIds->count(), 'missing' => $employees->pluck('id')->diff($presentIds)->diff($absentIds)->count(), 'branches' => $rows->values(), 'pending' => $pending, 'activity' => $sessions->sortByDesc('check_in_at')->take(10)->values(), 'trend' => $this->dashboardTrend($user, $filters, $ids), 'leave_types' => $this->dashboardLeaveTypes($date, $ids)];
    }

    public function dashboardChart(User $user, array $filters): array
    {
        $date = CarbonImmutable::parse($filters['from'], 'Asia/Jakarta');
        $period = $filters['chart_period'];
        $start = match ($period) {
            'monthly' => $date->startOfMonth(),
            'yearly' => $date->startOfYear(),
            default => $date->subDays(6),
        };
        $officeIds = $this->offices($user, $filters);
        if ($filters['chart'] === 'leave') {
            return ['items' => $this->dashboardLeaveTypes($date->toDateString(), $officeIds, $start->toDateString(), ($filters['group'] ?? 'type') === 'gender')];
        }
        $days = $this->dashboardTrend($user, $filters, $officeIds, $start);
        if ($period === 'yearly') {
            $days = collect($days)->groupBy(fn (array $day): string => substr($day['date'], 0, 7))
                ->map(function (Collection $month, string $key): array {
                    $row = ['date' => $key.'-01', 'is_holiday' => false];
                    foreach (['late', 'cuti', 'sakit', 'izin', 'alpha'] as $metric) {
                        $row[$metric] = (int) $month->sum($metric);
                    }

                    return $row;
                })->values()->all();
        }

        return ['days' => $days];
    }

    /** @return list<array{label: string, count: int}> */
    private function dashboardLeaveTypes(string $date, array $officeIds, ?string $from = null, bool $byGender = false): array
    {
        $selectedDay = CarbonImmutable::parse($date, 'Asia/Jakarta');
        $start = $from ?? $selectedDay->subDays(6)->toDateString();
        $end = min($date, today('Asia/Jakarta')->toDateString());
        if ($start > $end) {
            return [];
        }

        $requests = EmployeeRequest::query()->whereIn('office_id', $officeIds)
            ->where('type', 'cuti')->where('status', 'approved')
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)
            ->get(['details', 'employee_id']);
        if ($requests->isEmpty()) {
            return [];
        }

        if ($byGender) {
            $genders = Employee::whereIn('id', $requests->pluck('employee_id'))->pluck('gender', 'id');

            return $requests->countBy(fn (EmployeeRequest $request): string => match ($genders[$request->employee_id] ?? null) {
                'male' => 'Laki-laki',
                'female' => 'Perempuan',
                default => 'Belum tercatat',
            })->map(fn (int $count, string $label): array => ['label' => $label, 'count' => $count])->values()->all();
        }
        $names = DB::table('leave_types')->pluck('name', 'id');

        return $requests->countBy(function (EmployeeRequest $request) use ($names): string {
            $typeId = (int) ($request->details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID);
            $savedName = trim($request->details['leave_type_name'] ?? '');

            return $names[$typeId] ?? ($savedName !== '' ? $savedName : 'Jenis tidak tercatat');
        })->sortKeys(SORT_NATURAL | SORT_FLAG_CASE)->sortDesc()
            ->map(fn (int $count, string $label): array => ['label' => $label, 'count' => $count])
            ->values()->all();
    }

    /** @return list<array{date: string, is_holiday: bool, late: int, cuti: int, sakit: int, izin: int, alpha: int}> */
    private function dashboardTrend(User $user, array $filters, array $officeIds, ?CarbonImmutable $start = null): array
    {
        $end = CarbonImmutable::parse($filters['from'], 'Asia/Jakarta');
        $start ??= $end->subDays(6);
        $filters = [...$filters, 'from' => $start->toDateString(), 'to' => $end->toDateString()];
        unset($filters['status'], $filters['similarity_range']);
        $holidays = DB::table('holidays')->whereBetween('date', [$filters['from'], $filters['to']])->pluck('date')->flip();
        $trend = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $trend[$date] = ['date' => $date, 'is_holiday' => $day->isSunday() || $holidays->has($date), 'late' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0];
        }

        foreach ($this->attendanceQueries($user, $filters) as $query) {
            $counts = DB::query()->fromSub($query->reorder(), 'trend_rows')
                ->select('work_date')
                ->selectRaw("COUNT(CASE WHEN status = 'terlambat' AND check_in_at IS NOT NULL THEN 1 END) AS late")
                ->selectRaw("COUNT(CASE WHEN status = 'alpha' THEN 1 END) AS alpha")
                ->groupBy('work_date')->get();
            foreach ($counts as $day) {
                $trend[$day->work_date]['late'] = (int) $day->late;
                $trend[$day->work_date]['alpha'] = (int) $day->alpha;
            }
        }

        $lastDay = min($filters['to'], today('Asia/Jakarta')->toDateString());
        if ($lastDay >= $filters['from']) {
            foreach ($this->calendar->workingDates($filters['from'], $lastDay) as $date => $weekly) {
                $counts = $this->approvedAbsencesOn($date, $weekly, $officeIds, $filters)
                    ->whereIn('employee_requests.type', ['cuti', 'sakit', 'izin'])
                    ->toBase()->select('employee_requests.type')
                    ->selectRaw('COUNT(DISTINCT employee_requests.employee_id) AS total')
                    ->groupBy('employee_requests.type')->pluck('total', 'type');
                foreach ($counts as $type => $total) {
                    $trend[$date][$type] = (int) $total;
                }
            }
        }

        return array_values($trend);
    }
}
