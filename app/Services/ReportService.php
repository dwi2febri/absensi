<?php

namespace App\Services;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Pagination\LengthAwarePaginator;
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
        foreach ($rows as $row) {
            foreach (['check-in' => 'check_in', 'check-out' => 'check_out'] as $action => $attribute) {
                $event = $row->effectiveEvent($events->get($row->id, collect()), $action);
                $score = $event?->face_result['similarity_percent'] ?? null;
                $row->{$attribute.'_similarity_percent'} = is_numeric($score) && $score >= 0 && $score <= 100 ? (float) $score : null;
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

    /** @return array{absent: int, late_clock_in: int, early_clock_out: int, no_clock_in: int, no_clock_out: int, sakit: int, cuti: int} */
    public function attendanceSummary(User $user, array $filters): array
    {
        unset($filters['status'], $filters['similarity_range']);
        $summary = array_fill_keys(['absent', 'late_clock_in', 'early_clock_out', 'no_clock_in', 'no_clock_out', 'sakit', 'cuti'], 0);
        $cases = [
            'absent' => "status = 'alpha'",
            'late_clock_in' => 'late_minutes > 0',
            'early_clock_out' => 'early_minutes > 0',
            'no_clock_in' => 'check_in_at IS NULL',
            'no_clock_out' => 'check_in_at IS NOT NULL AND check_out_at IS NULL',
        ];
        foreach ($this->attendanceQueries($user, $filters) as $query) {
            $daily = DB::query()->fromSub($query->reorder(), 'recap_rows')->select('employee_id', 'work_date')->groupBy('employee_id', 'work_date');
            foreach ($cases as $key => $condition) {
                $daily->selectRaw("MAX(CASE WHEN {$condition} THEN 1 ELSE 0 END) AS {$key}");
            }
            $totals = DB::query()->fromSub($daily, 'daily_totals');
            foreach (array_keys($cases) as $key) {
                $totals->selectRaw("COALESCE(SUM({$key}), 0) AS {$key}");
            }
            $counts = $totals->first();
            foreach (array_keys($cases) as $key) {
                $summary[$key] += (int) $counts->{$key};
            }
        }

        $to = min($filters['to'], today('Asia/Jakarta')->toDateString());
        if ($to < $filters['from']) {
            return $summary;
        }
        $officeIds = $this->offices($user, $filters);
        foreach ($this->calendar->workingDates($filters['from'], $to) as $date => $weekly) {
            $approved = EmployeeRequest::whereIn('office_id', $officeIds)->where('status', 'approved')->whereIn('type', ['sakit', 'cuti'])
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
                ->when($filters['employee_id'] ?? null, fn ($query, $employeeId) => $query->where('employee_id', $employeeId))
                ->when($weekly === null, fn ($query) => $query->whereExists(DB::table('work_schedules')
                    ->whereColumn('employee_id', 'employee_requests.employee_id')->where('work_date', $date)));
            $counts = $approved->selectRaw("COUNT(DISTINCT CASE WHEN type = 'sakit' THEN employee_id END) AS sakit, COUNT(DISTINCT CASE WHEN type = 'cuti' THEN employee_id END) AS cuti")->first();
            $summary['sakit'] += (int) $counts->sakit;
            $summary['cuti'] += (int) $counts->cuti;
        }

        return $summary;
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
        $sessionRows = $sessions->select('id', 'employee_id', 'work_date', 'status', 'check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'employee_snapshot')
            ->selectRaw('NULL AS employee_name, NULL AS nip, NULL AS office_name')->toBase();
        if (isset($filters['similarity_range']) || ($status && $status !== 'alpha') || $lastClosedDay < $filters['from']) {
            yield $sessionRows->orderBy('work_date', $direction)->orderBy('id', $direction);

            return;
        }

        $manualDates = DB::table('work_schedules')->whereBetween('work_date', [$filters['from'], $lastClosedDay])->distinct()->pluck('work_date')->flip();
        $alphaDates = [];
        foreach ($this->calendar->workingDates($filters['from'], $lastClosedDay) as $date => $weekly) {
            if ($weekly !== null || $manualDates->has($date)) {
                $alphaDates[$date] = $weekly !== null;
            }
        }
        $officeIds = $this->offices($user, $filters);
        $dates = $sessionRows->clone()->select('work_date')->distinct()->pluck('work_date')->merge(array_keys($alphaDates))->unique();
        $dates = $descending ? $dates->sortDesc() : $dates->sort();
        foreach ($dates as $date) {
            $rows = $sessionRows->clone()->where('work_date', $date);
            if (array_key_exists($date, $alphaDates)) {
                $rows->unionAll($this->alphaRows($date, $alphaDates[$date], $officeIds, $filters['employee_id'] ?? null));
            }

            yield DB::query()->fromSub($rows, 'attendance_rows')->orderBy('id', $direction)->orderBy('employee_id');
        }
    }

    private function alphaRows(string $date, bool $weekly, array $officeIds, ?int $employeeId): Query
    {
        $placement = DB::table('employee_assignments')->select('office_id')->whereColumn('employee_id', 'employees.id')
            ->where('valid_from', '<=', $date)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))
            ->orderByDesc('valid_from')->orderByDesc('id')->limit(1);
        $dayEnd = CarbonImmutable::parse($date, 'Asia/Jakarta')->addDay()->utc();
        $staff = Employee::query()->select('employees.id', 'name', 'nip', 'office_id')->selectSub($placement, 'historical_office_id')
            ->where('active', true)->where(fn ($query) => $query->whereNull('created_at')->orWhere('created_at', '<', $dayEnd))
            ->when($employeeId, fn ($query) => $query->whereKey($employeeId))
            ->when(! $weekly, fn ($query) => $query->whereExists(
                DB::table('work_schedules')->whereColumn('employee_id', 'employees.id')->where('work_date', $date)
            ))
            ->whereNotExists(AttendanceSession::whereColumn('employee_id', 'employees.id')->where('work_date', $date)->whereNotNull('check_in_at')->toBase())
            ->whereNotExists(EmployeeRequest::whereColumn('employee_id', 'employees.id')->whereIn('type', ['cuti', 'sakit', 'izin'])
                ->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->toBase());

        return DB::query()->fromSub($staff->toBase(), 'staff')
            ->join('offices', 'offices.id', '=', DB::raw('COALESCE(staff.historical_office_id, staff.office_id)'))
            ->whereIn('offices.id', $officeIds)
            ->where(fn ($query) => $query->whereNotNull('staff.historical_office_id')
                ->orWhereNotExists(DB::table('employee_assignments')->whereColumn('employee_id', 'staff.id')))
            ->selectRaw("NULL AS id, staff.id AS employee_id, ? AS work_date, 'alpha' AS status, NULL AS check_in_at, NULL AS check_out_at,
                NULL AS late_minutes, NULL AS early_minutes, NULL AS employee_snapshot, staff.name AS employee_name, staff.nip, offices.name AS office_name", [$date]);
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
            $attended = $sessions->filter(fn ($s) => in_array($s->employee_snapshot['office_id'], $officeIds->all()))->pluck('employee_id')->unique();
            $leave = $absences->whereIn('employee_id', $staff->pluck('id'))->pluck('employee_id')->unique()->diff($attended);

            return ['id' => $office->id, 'name' => $office->name, 'total' => $staff->count(), 'present' => $attended->count(), 'leave' => $leave->count(), 'missing' => $staff->pluck('id')->diff($attended)->diff($leave)->count()];
        });

        return ['total' => $employees->count(), 'present' => $presentIds->count(), 'late' => $sessions->where('status', 'terlambat')->count(), 'leave' => $absentIds->count(), 'missing' => $employees->pluck('id')->diff($presentIds)->diff($absentIds)->count(), 'branches' => $rows->values(), 'pending' => $pending, 'activity' => $sessions->sortByDesc('check_in_at')->take(10)->values()];
    }
}
