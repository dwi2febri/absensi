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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class ReportService
{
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

    /** @return Collection<int, array<string, int|string>> */
    public function attendanceRecap(User $user, array $filters): Collection
    {
        unset($filters['status'], $filters['similarity_range']);
        $officeIds = $this->offices($user, $filters);
        $counts = array_fill_keys(['work_days', 'attendance_days', 'absent', 'late_clock_in', 'early_clock_out', 'no_clock_in', 'no_clock_out', 'sakit', 'cuti'], 0);
        $rows = [];
        $addEmployee = function (int $id, string $name, string $nip, string $office) use (&$rows, $counts): void {
            $rows[$id] ??= ['employee_id' => $id, 'name' => $name, 'nip' => $nip, 'office_name' => $office, ...$counts];
        };
        $staff = Employee::query()->join('offices', 'offices.id', '=', 'employees.office_id')
            ->whereIn('employees.office_id', $officeIds)->where('employees.active', true)
            ->when(trim($filters['q'] ?? ''), fn ($query, $search) => $query->where('employees.name', 'like', '%'.$search.'%'))
            ->when($filters['employee_id'] ?? null, fn ($query, $id) => $query->where('employees.id', $id))
            ->get(['employees.id', 'employees.name', 'employees.nip', 'offices.name as office_name']);
        foreach ($staff as $employee) {
            $addEmployee($employee->id, $employee->name, $employee->nip, $employee->office_name);
        }
        $cases = [
            'attendance_days' => "check_in_at IS NOT NULL OR check_out_at IS NOT NULL OR LOWER(JSON_EXTRACT(schedule_snapshot, '$.source')) IN ('import_presence', '\"import_presence\"')",
            'absent' => "status = 'alpha'",
            'late_clock_in' => 'late_minutes > 0',
            'early_clock_out' => 'early_minutes > 0',
            'no_clock_in' => 'check_in_at IS NULL',
            'no_clock_out' => "check_in_at IS NOT NULL AND check_out_at IS NULL AND
                (COALESCE(LOWER(JSON_EXTRACT(schedule_snapshot, '$.overnight_checkout')),
                    CASE WHEN LOWER(JSON_EXTRACT(schedule_snapshot, '$.flexible')) IN ('1', 'true')
                        AND EXISTS (SELECT 1 FROM employees WHERE employees.id = recap_rows.employee_id AND LOWER(TRIM(employees.position)) = ?)
                        THEN 'true' ELSE 'false' END) NOT IN ('1', 'true') OR check_in_at < ?)",
        ];
        foreach ($this->attendanceQueries($user, $filters) as $query) {
            $daily = DB::query()->fromSub($query->reorder(), 'recap_rows')->select('employee_id', 'work_date')
                ->selectRaw('MAX(employee_name) AS employee_name, MAX(nip) AS nip, MAX(office_name) AS office_name, MAX(employee_snapshot) AS employee_snapshot')
                ->groupBy('employee_id', 'work_date');
            foreach ($cases as $key => $condition) {
                $bindings = $key === 'no_clock_out' ? [AttendanceService::OVERNIGHT_POSITION, now('UTC')->subHours(24)->toDateTimeString()] : [];
                $daily->selectRaw("MAX(CASE WHEN status NOT IN ('cuti', 'sakit', 'izin') AND ({$condition}) THEN 1 ELSE 0 END) AS {$key}", $bindings);
            }
            foreach ($daily->get() as $day) {
                $snapshot = json_decode($day->employee_snapshot ?? '{}', true) ?? [];
                $addEmployee((int) $day->employee_id, $day->employee_name ?? $snapshot['name'] ?? '-', $day->nip ?? $snapshot['nip'] ?? '-', $day->office_name ?? $snapshot['office_name'] ?? '-');
                foreach (array_keys($cases) as $key) {
                    $rows[$day->employee_id][$key] += (int) $day->{$key};
                }
            }
        }
        $to = min($filters['to'], today('Asia/Jakarta')->toDateString());
        if ($to >= $filters['from']) {
            foreach ($this->calendar->workingDates($filters['from'], $to) as $date => $weekly) {
                $approved = $this->approvedAbsencesOn($date, $weekly, $officeIds, $filters)
                    ->join('offices', 'offices.id', '=', 'employee_requests.office_id')
                    ->whereIn('employee_requests.type', ['sakit', 'cuti'])
                    ->select('employee_requests.employee_id', 'employees.name', 'employees.nip')
                    ->selectRaw("MAX(offices.name) AS office_name, MAX(CASE WHEN employee_requests.type = 'sakit' THEN 1 ELSE 0 END) AS sakit, MAX(CASE WHEN employee_requests.type = 'cuti' THEN 1 ELSE 0 END) AS cuti")
                    ->groupBy('employee_requests.employee_id', 'employees.name', 'employees.nip')->get();
                foreach ($approved as $leave) {
                    $addEmployee((int) $leave->employee_id, $leave->name, $leave->nip, $leave->office_name);
                    $rows[$leave->employee_id]['sakit'] += (int) $leave->sakit;
                    $rows[$leave->employee_id]['cuti'] += (int) $leave->cuti;
                }
            }
        }

        foreach ($this->scheduledWorkDayCounts(array_keys($rows), $officeIds, $filters['from'], $filters['to']) as $id => $count) {
            $rows[$id]['work_days'] = $count;
        }

        return collect($rows)->sortBy([['name', 'asc'], ['employee_id', 'asc']])->values();
    }

    /** @return iterable<int, int> */
    private function scheduledWorkDayCounts(array $employeeIds, array $officeIds, string $from, string $to): iterable
    {
        $employees = Employee::whereIntegerInRaw('id', $employeeIds)->get(['id', 'office_id', 'position'])->keyBy('id');
        $placements = DB::table('employee_assignments')->whereIntegerInRaw('employee_id', $employeeIds)
            ->orderByDesc('valid_from')->orderByDesc('id')->get(['employee_id', 'office_id', 'valid_from', 'valid_until'])->groupBy('employee_id');
        $offices = array_fill_keys($officeIds, true);
        foreach ($this->calendar->ranges($employees, $from, $to, useCurrentWeeklyFallback: true) as $id => $schedule) {
            $employee = $employees[$id];
            $history = $placements[$id] ?? null;
            $count = 0;
            foreach ($schedule as $day) {
                $date = $day['work_date'];
                $office = $history?->first(
                    fn (object $placement): bool => $placement->valid_from <= $date && ($placement->valid_until === null || $placement->valid_until >= $date)
                )?->office_id ?? $employee->office_id;
                $count += (int) isset($offices[$office]);
            }
            yield $id => $count;
        }
    }

    private function approvedAbsencesOn(string $date, ?array $weekly, array $officeIds, array $filters): Builder
    {
        return EmployeeRequest::query()->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
            ->whereIn('employee_requests.office_id', $officeIds)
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
                $rows->unionAll($this->alphaRows($date, $alphaDates[$date], $officeIds, array_keys($flexibleRules[$date]), $filters['employee_id'] ?? null, $filters['q'] ?? null));
            }

            yield DB::query()->fromSub($rows, 'attendance_rows')->orderBy('id', $direction)->orderBy('employee_id');
        }
    }

    private function alphaRows(string $date, bool $weekly, array $officeIds, array $flexiblePositions, ?int $employeeId, ?string $search = null): Query
    {
        $weekday = CarbonImmutable::parse($date, 'Asia/Jakarta')->isoWeekday();
        $flexibleCustom = $this->calendar->customSchedulesOn($date, 'employees.id')
            ->where("shifts.daily_times->{$weekday}->flexible", true);
        $placement = DB::table('employee_assignments')->select('office_id')->whereColumn('employee_id', 'employees.id')
            ->where('valid_from', '<=', $date)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))
            ->orderByDesc('valid_from')->orderByDesc('id')->limit(1);
        $dayEnd = CarbonImmutable::parse($date, 'Asia/Jakarta')->addDay()->utc();
        $staff = Employee::query()->select('employees.id', 'name', 'nip', 'office_id')->selectSub($placement, 'historical_office_id')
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

        return ['total' => $employees->count(), 'present' => $presentIds->count(), 'late' => $sessions->where('status', 'terlambat')->count(), 'leave' => $absentIds->count(), 'missing' => $employees->pluck('id')->diff($presentIds)->diff($absentIds)->count(), 'branches' => $rows->values(), 'pending' => $pending, 'activity' => $sessions->sortByDesc('check_in_at')->take(10)->values(), 'trend' => $this->dashboardTrend($user, $filters, $ids)];
    }

    /** @return list<array{date: string, late: int, cuti: int, sakit: int, izin: int, alpha: int}> */
    private function dashboardTrend(User $user, array $filters, array $officeIds): array
    {
        $end = CarbonImmutable::parse($filters['from'], 'Asia/Jakarta');
        $start = $end->subDays(6);
        $filters = [...$filters, 'from' => $start->toDateString(), 'to' => $end->toDateString()];
        unset($filters['status'], $filters['similarity_range']);
        $trend = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $trend[$date] = ['date' => $date, 'late' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 0, 'alpha' => 0];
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
