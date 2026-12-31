<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\EmployeeRequest;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Access;
use App\Services\AdminAccessSettings;
use App\Services\AnnualLeaveService;
use App\Services\ApnsStatus;
use App\Services\ApplicationSettings;
use App\Services\AttendanceBreakdown;
use App\Services\AttendancePhotoStore;
use App\Services\AttendanceService;
use App\Services\EmployeeDirectory;
use App\Services\EmployeePhotos;
use App\Services\EmployeeSso;
use App\Services\FaceEnrollmentService;
use App\Services\FailedAccessAudit;
use App\Services\FcmStatus;
use App\Services\HomeBanners;
use App\Services\NationalHolidayService;
use App\Services\NotificationBroadcasts;
use App\Services\ReportService;
use App\Services\RequestService;
use App\Services\SemarDataApi;
use App\Services\SimpegService;
use App\Services\StorageManager;
use App\Services\WorkCalendarService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    private const BULK_APPROVAL_TYPES = ['koreksi', 'cuti', 'sakit', 'izin'];

    public function index(Request $r, ReportService $reports, string $page = 'dashboard'): Response
    {
        abort_if($r->user()->role === 'pegawai', 403);
        $page = $page === 'reports' ? 'attendance' : $page;
        if (in_array($page, ['users', 'storage', 'apk-releases'], true)) {
            Access::manage($r->user());
        }
        if ($page === 'apk-releases') {
            abort_unless(Access::global($r->user()), 403);
        }
        if ($page === 'audit-logs') {
            abort_unless(Access::admin($r->user()) || $r->user()->role === 'admin', 403);
        }
        if ($page === 'leave-types') {
            abort_unless(Access::global($r->user()), 403);
        }
        $validated = $r->validate([...EmployeeDirectory::FILTER_RULES, 'from' => 'required_if:period_mode,range|nullable|date_format:Y-m-d', 'to' => 'required_if:period_mode,range|nullable|date_format:Y-m-d'.($r->filled('from') ? '|after_or_equal:from' : ''), 'similarity_range' => 'nullable|integer|in:0,25,50,75', 'status' => 'nullable|string|max:30', 'per_page' => 'nullable|integer|in:15,25,50,100', 'leave_year' => 'nullable|integer|between:2020,2100', 'calendar_year' => 'nullable|integer|between:2020,2100',
            'storage_tab' => 'nullable|in:documents,requests,registrations,recycle', 'storage_action' => 'nullable|in:check-in,check-out', 'view' => 'nullable|in:recap,breakdown', 'period_mode' => 'nullable|in:month,range', 'period_month' => 'nullable|date_format:Y-m', 'breakdown_codes' => 'nullable|in:single,all', 'breakdown_code' => ['nullable', 'string', 'max:12', 'regex:/^(?:-|[A-Z][A-Z0-9]{0,11})$/D'],
            'selected_request' => 'nullable|integer|min:1', 'request_type' => 'nullable|in:'.implode(',', self::BULK_APPROVAL_TYPES), 'approval_blocked' => 'nullable|boolean', 'audit_action' => 'nullable|string|max:100', 'audit_tab' => 'nullable|in:activity,failed', 'users_tab' => 'nullable|in:roles,users,menus,approvals',
        ]);
        $filters = [...$validated, 'from' => $r->input('from') ?: today('Asia/Jakarta')->toDateString(), 'to' => $r->input('to') ?: ($r->input('from') ?: today('Asia/Jakarta')->toDateString())];
        if ($page === 'attendance' && ($filters['view'] ?? null) === 'breakdown') {
            $filters = AttendanceBreakdown::period($filters);
        }
        if (in_array($page, ['requests', 'claims', 'overtime', 'storage'], true)) {
            $filters['from'] = $validated['from'] ?? null;
            $filters['to'] = $validated['to'] ?? null;
        }
        $user = $r->user();
        $ids = $reports->offices($user, $filters);
        $offices = Access::scope(Office::query(), $user, 'id')->orderBy('code')->get(['id', 'code', 'name', 'type', 'branch_id', 'active', 'address']);
        $branchOffices = $offices->where('active', true);
        $base = ['page' => $page, 'filters' => $filters, 'branches' => $branchOffices->whereIn('type', ['KP', 'KW'])->map(fn ($office) => ['id' => -$office->id, 'code' => $office->code, 'name' => $office->name])->values()->concat(Branch::whereIn('id', $branchOffices->where('type', 'KC')->pluck('branch_id')->filter())->orderBy('code')->get()), 'offices' => $offices, 'isAdmin' => Access::admin($user)];
        $base['canManageLeaveTypes'] = Access::admin($user) && Access::global($user);
        $base['canManageUsers'] = Access::admin($user);
        $base['canManageAndroidReleases'] = Access::admin($user) && Access::global($user);
        $base['visibleMenus'] = app(AdminAccessSettings::class)->visibleMenus($user);
        $base['canViewAudit'] = Access::admin($user) || $user->role === 'admin';
        $data = match ($page) {
            'dashboard' => $reports->dashboard($user, $filters),
            'offices' => ['mapConfig' => ['apiKey' => config('hadir.google_maps_browser_key'), 'mapId' => config('hadir.google_maps_map_id')], 'locations' => AttendanceLocation::whereIn('office_id', $ids)->where('assignment_only', false)->get(), 'assignments' => LocationAssignment::whereIn('attendance_location_id', AttendanceLocation::whereIn('office_id', $ids)->select('id'))->get()],
            'employees' => function () use ($user, $filters): array {
                $simpeg = app(SimpegService::class);
                $driver = $simpeg->driver();
                if ($driver === SimpegService::LIVE_DRIVER) {
                    $simpeg->refreshLive();
                }

                return [...app(EmployeeDirectory::class)->data($user, $filters),
                    'simpegSource' => $driver,
                    'simpegLiveInterval' => SimpegService::LIVE_INTERVAL_SECONDS,
                ];
            },
            'attendance' => [
                'workUnits' => Access::scope(Employee::query(), $user)->where('active', true)->whereNotNull('work_unit')->where('work_unit', '!=', '')
                    ->distinct()->orderBy('work_unit')->pluck('work_unit')->map(fn (string $unit): array => ['value' => $unit, 'label' => $unit]),
                'rows' => fn () => in_array($filters['view'] ?? null, ['recap', 'breakdown'], true) ? $reports->paginateAttendanceRecap($user, $filters) : $reports->paginateAttendance($user, $filters),
                ...(($filters['view'] ?? null) === 'breakdown' ? ['breakdown' => [
                    'dates' => AttendanceBreakdown::dates($filters), 'identity' => AttendanceBreakdown::IDENTITY,
                    'totals' => AttendanceBreakdown::TOTALS, 'legend' => AttendanceBreakdown::legend(), 'colors' => AttendanceBreakdown::COLORS,
                ]] : []),
                'exports' => fn () => DB::table('report_exports')->where('user_id', $user->id)
                    ->where('status', 'ready')->whereNotNull('path')->where('expires_at', '>', now())
                    ->latest('id')->limit(10)->get(['id', 'format', 'filters', 'created_at', 'expires_at'])
                    ->map(function (object $export): array {
                        $filters = json_decode($export->filters, true);

                        return [
                            'id' => $export->id,
                            'format' => $export->format,
                            'from' => $filters['from'] ?? null,
                            'to' => $filters['to'] ?? null,
                            'created_at' => $export->created_at,
                            'download_url' => URL::temporarySignedRoute('reports.download', Carbon::parse($export->expires_at), ['id' => $export->id]),
                            'delete_url' => route('reports.destroy', ['id' => $export->id]),
                        ];
                    }),
            ],
            'leave-types' => ['rows' => DB::table('leave_types')->orderByDesc('active')->orderBy('name')->paginate(20)],
            'requests', 'claims', 'overtime' => $this->requestData($r, $ids, $page, $filters),
            'schedules' => ['customSchedules' => DB::table('employee_custom_schedules')->whereNull('stopped_on')->whereIn('employee_id', Employee::whereIn('office_id', $ids)->select('id'))->orderByDesc('id')->paginate(15, ['*'], 'custom_page')->withQueryString(), 'shifts' => Shift::where('assignment_only', false)->orderBy('id')->get(), 'shiftNames' => Shift::withTrashed()->pluck('name', 'id'), 'rows' => WorkSchedule::whereIn('employee_id', Employee::whereIn('office_id', $ids)->select('id'))->orderByDesc('work_date')->paginate(20)->withQueryString(), 'employees' => Employee::whereIn('office_id', $ids)->orderBy('name')->get(['id', 'name', 'nip', 'office_id', 'position', 'active']), 'holidays' => DB::table('holidays')->whereYear('date', $filters['calendar_year'] ?? today('Asia/Jakarta')->year)->orderBy('date')->get(), 'calendarYear' => (int) ($filters['calendar_year'] ?? today('Asia/Jakarta')->year), 'holidaySync' => DB::table('holiday_syncs')->where('year', $filters['calendar_year'] ?? today('Asia/Jakarta')->year)->first(), 'activePattern' => DB::table('weekly_schedule_activations')->where('effective_from', '<=', today('Asia/Jakarta')->toDateString())->orderByDesc('effective_from')->first(), 'canActivateAll' => Access::global($user), 'employeeCount' => Employee::where('active', true)->whereIn('office_id', $ids)->count(), 'flexiblePositions' => Access::admin($user) && Access::global($user) ? app(WorkCalendarService::class)->flexiblePositionSettings() : null, 'assignmentPositions' => Access::admin($user) ? app(WorkCalendarService::class)->assignmentPositionOptions($user) : []],
            'documents' => ['rows' => Document::where(fn ($q) => $q->where(fn ($q) => $q->whereNull('employee_id')->where(fn ($q) => $q->whereNull('office_id')->orWhereIn('office_id', $ids)))->orWhereIn('employee_id', Employee::whereIn('office_id', $ids)->select('id')))->orderByDesc('id')->paginate(15), 'employees' => Employee::whereIn('office_id', $ids)->where('active', true)->orderBy('name')->get(['id', 'name']), 'announcements' => Announcement::where(fn ($q) => $q->whereNull('office_id')->orWhereIn('office_id', $ids))->orderByDesc('id')->get(), 'canDeleteCompanyContent' => Access::admin($user) && Access::global($user)],
            'users' => ['positionOptions' => Employee::where('active', true)->whereIn('office_id', $ids)->whereNotNull('position')->where('position', '!=', '')->distinct()->orderBy('position')->pluck('position'), 'adminSettings' => $user->role === 'super_admin' ? app(AdminAccessSettings::class)->values() : null, 'menuOptions' => AdminAccessSettings::MENUS, 'requestTypes' => AdminAccessSettings::REQUESTS, 'roles' => DB::table('admin_roles')->orderBy('name')->get(['id', 'name', 'base_role']), 'rows' => User::whereIn('role', ['super_admin', 'admin_sdm', 'admin'])->when(! Access::global($user), fn ($q) => $q->where(fn ($q) => $q->whereIn('id', DB::table('audit_logs')->where('user_id', $user->id)->where('action', 'user.create')->select('subject'))->orWhere('id', $user->id)))->when(! empty($filters['q']), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$filters['q'].'%')->orWhere('username', 'like', '%'.$filters['q'].'%')->orWhere('email', 'like', '%'.$filters['q'].'%')))->orderBy('created_at')->orderBy('id')->paginate(20)->withQueryString()],
            'audit-logs' => $this->auditData($user, $filters),
            'storage' => app(StorageManager::class)->data($user, $filters),
            'apk-releases' => ['releases' => DB::table('android_releases')->orderByDesc('build_number')->limit(30)->get(['id', 'version', 'build_number', 'notes', 'size', 'sha256', 'created_at'])->map(fn ($release) => [...(array) $release, 'download_url' => route('android.download', ['release' => $release->id])])],
            'settings' => $this->settings($r),
            'api-docs' => app(SemarDataApi::class)->documentation($user),
            default => abort(404),
        };

        return Inertia::render('Admin', [...$base, 'data' => $data]);
    }

    private function auditData(User $user, array $filters): array
    {
        $failed = ($filters['audit_tab'] ?? null) === 'failed';
        $query = AuditLog::query()->leftJoin('users', 'users.id', '=', 'audit_logs.user_id');
        if ($failed) {
            $query->whereIn('audit_logs.action', FailedAccessAudit::ACTIONS)
                ->when(! Access::global($user), fn ($query) => $query->where(fn ($scope) => $scope
                    ->where('audit_logs.user_id', $user->id)
                    ->orWhereIn('audit_logs.user_id', Employee::whereIn('office_id', Access::officeIds($user))->select('user_id'))));
        } else {
            $query->whereNotIn('audit_logs.action', FailedAccessAudit::ACTIONS)
                ->when(! Access::global($user), fn ($query) => $query->where('audit_logs.user_id', $user->id));
        }

        $actions = $failed ? FailedAccessAudit::ACTIONS : (clone $query)->distinct()->orderBy('action')->pluck('action');
        $columns = ['audit_logs.id', 'audit_logs.action', 'audit_logs.subject', 'audit_logs.created_at', 'users.name as user_name'];
        if ($failed) {
            $columns[] = 'audit_logs.changes';
        }
        $rows = $query->when(filled($filters['q'] ?? null), fn ($query) => $query->where(fn ($search) => $search
            ->where('users.name', 'like', '%'.$filters['q'].'%')
            ->orWhere('audit_logs.subject', 'like', '%'.$filters['q'].'%')))
            ->when(filled($filters['audit_action'] ?? null), fn ($query) => $query->where('audit_logs.action', $filters['audit_action']))
            ->whereBetween('audit_logs.created_at', [
                Carbon::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->setTimezone(config('app.timezone')),
                Carbon::parse($filters['to'], 'Asia/Jakarta')->endOfDay()->setTimezone(config('app.timezone')),
            ])
            ->orderByDesc('audit_logs.id')->paginate(25, $columns)->withQueryString();

        return ['tab' => $failed ? 'failed' : 'activity', 'rows' => $rows, 'actions' => $actions];
    }

    public function updateAttendanceTimes(Request $r, AttendanceSession $attendance): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::scope(Office::withTrashed(), $r->user(), 'id')->whereKey($attendance->employee_snapshot['office_id'] ?? 0)->exists(), 404);
        $data = $r->validate([
            'check_in_date' => 'nullable|required_with:check_in_time|date_format:Y-m-d',
            'check_in_time' => 'nullable|date_format:H:i',
            'check_out_date' => 'nullable|required_with:check_out_time|date_format:Y-m-d',
            'check_out_time' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:1000',
        ]);
        $entry = ! empty($data['check_in_time']) ? CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['check_in_date'].' '.$data['check_in_time'], 'Asia/Jakarta')->utc() : null;
        $exit = ! empty($data['check_out_time']) ? CarbonImmutable::createFromFormat('!Y-m-d H:i', $data['check_out_date'].' '.$data['check_out_time'], 'Asia/Jakarta')->utc() : null;
        if ($entry === null && $exit === null) {
            throw ValidationException::withMessages(['check_in_time' => 'Isi minimal salah satu waktu Clock In atau Clock Out.']);
        }
        if ($entry && $exit && $exit->lte($entry)) {
            throw ValidationException::withMessages(['check_out_time' => 'Clock Out harus setelah Clock In.']);
        }
        if ($entry?->isFuture() || $exit?->isFuture()) {
            throw ValidationException::withMessages(['operation' => 'Waktu kehadiran tidak boleh di masa depan.']);
        }

        DB::transaction(function () use ($r, $attendance, $data, $entry, $exit): void {
            Employee::whereKey($attendance->employee_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            $schedule = $session->schedule_snapshot;
            if (empty($schedule['start']) || empty($schedule['end'])) {
                throw ValidationException::withMessages(['operation' => 'Jadwal pada catatan kehadiran belum tersedia.']);
            }
            foreach (['check_in_time' => $entry, 'check_out_time' => $exit] as $field => $time) {
                if ($time && ! AttendanceService::clockTimeFitsSchedule($schedule, $time, $field === 'check_out_time' ? $entry : null)) {
                    throw ValidationException::withMessages([$field => 'Waktu harus sesuai tanggal dan jadwal kehadiran.']);
                }
            }
            $fields = ['check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'status'];
            $before = $session->only($fields);
            [$late, $early] = AttendanceService::timingMinutes($schedule, $entry, $exit);
            $session->update([
                'check_in_at' => $entry, 'check_out_at' => $exit, 'late_minutes' => $late,
                'early_minutes' => $early,
                'status' => $late > 0 ? 'terlambat' : 'hadir',
            ]);
            Access::audit($r->user(), 'attendance.correct', (string) $session->id, [
                'before' => $before, 'after' => $session->only($fields), 'reason' => $data['reason'], 'source' => 'admin',
            ]);
        });

        return back()->with('success', 'Jam kehadiran berhasil diperbarui.');
    }

    public function cancelAttendanceCorrection(Request $r, AttendanceSession $attendance): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::scope(Office::withTrashed(), $r->user(), 'id')->whereKey($attendance->employee_snapshot['office_id'] ?? 0)->exists(), 404);
        $data = $r->validate([
            'clock' => ['required', Rule::in(['check-in', 'check-out'])],
            'correction_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($r, $attendance, $data): void {
            Employee::whereKey($attendance->employee_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::whereKey($attendance->id)->lockForUpdate()->firstOrFail();
            $audits = AuditLog::where('action', 'attendance.correct')->where('subject', (string) $session->id)->orderByDesc('id')->get(['id', 'changes']);
            $correction = $session->adminCorrection($audits, $data['clock']);
            if ($correction === null || $correction->id !== (int) $data['correction_id']) {
                throw ValidationException::withMessages(['operation' => 'Koreksi admin sudah berubah atau sudah dibatalkan. Muat ulang detail kehadiran.']);
            }
            $column = $data['clock'] === 'check-in' ? 'check_in_at' : 'check_out_at';
            $fields = ['check_in_at', 'check_out_at', 'late_minutes', 'early_minutes', 'status'];
            $before = $session->only($fields);
            $original = $correction->changes['before'][$column];
            if ($original === null) {
                $cameraEvents = AttendanceEvent::where('attendance_session_id', $session->id)->where('action', $data['clock'])->orderBy('id')->get();
                $original = ($data['clock'] === 'check-in' ? $cameraEvents->first() : $cameraEvents->last())?->server_time;
            }
            $session->{$column} = $original;
            if ($session->check_in_at && $session->check_out_at && $session->check_out_at->lte($session->check_in_at)) {
                throw ValidationException::withMessages(['operation' => 'Pembatalan membuat Clock Out mendahului Clock In. Periksa koreksi jam pasangannya terlebih dahulu.']);
            }
            $schedule = $session->schedule_snapshot;
            if (empty($schedule['start']) || empty($schedule['end'])) {
                throw ValidationException::withMessages(['operation' => 'Jadwal pada catatan kehadiran belum tersedia.']);
            }
            [$late, $early] = AttendanceService::timingMinutes($schedule, $session->check_in_at, $session->check_out_at);
            $previousStatus = $correction->changes['before']['status'] ?? 'alpha';
            $session->fill([
                'late_minutes' => $late, 'early_minutes' => $early,
                'status' => $session->check_in_at || $session->check_out_at ? ($late > 0 ? 'terlambat' : 'hadir')
                    : (in_array($previousStatus, ['hadir', 'terlambat'], true) ? 'alpha' : $previousStatus),
            ]);
            $events = AttendanceEvent::where('attendance_session_id', $session->id)->orderBy('id')->get();
            $restoredSource = $session->clockSource($audits->filter(fn ($audit) => $audit->id < $correction->id), $data['clock'], $session->effectiveEvent($events, $data['clock']));
            $session->save();
            Access::audit($r->user(), 'attendance.correct', (string) $session->id, [
                'before' => $before, 'after' => $session->only($fields), 'reason' => $data['reason'],
                'source' => 'admin_cancel', 'cancel_clock' => $data['clock'],
                'cancelled_correction_id' => $correction->id, 'restored_source' => $restoredSource,
            ]);
        });

        return back()->with('success', 'Koreksi admin berhasil dibatalkan. Jam kehadiran dikembalikan.');
    }

    public function attendanceRecapDetail(Request $r, Employee $employee, ReportService $reports): JsonResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        $filters = $r->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
            'office_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'metric' => ['required', Rule::in(ReportService::RECAP_METRICS)],
            'work_unit' => ['nullable', 'string', 'max:255'],
        ]);
        $metric = $filters['metric'];
        unset($filters['metric']);
        $row = $reports->attendanceRecap($r->user(), [...$filters, 'employee_id' => $employee->id], $metric)->first();
        abort_if($row === null, 404);

        return response()->json(['data' => $row['days'], 'count' => $row[$metric]]);
    }

    public function attendanceDetail(Request $r, AttendanceSession $attendance): JsonResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        abort_unless(Access::scope(Office::withTrashed(), $r->user(), 'id')->whereKey($attendance->employee_snapshot['office_id'] ?? 0)->exists(), 404);
        $events = AttendanceEvent::where('attendance_session_id', $attendance->id)->orderBy('id')->get();
        $photoIds = DB::table('attendance_event_photos')->whereNull('deleted_at')->whereIn('attendance_event_id', $events->modelKeys())->pluck('attendance_event_id')->flip();
        $effectiveIds = collect(['check-in', 'check-out'])->map(fn ($action) => $attendance->effectiveEvent($events, $action)?->id)->filter();
        $audits = AuditLog::where('action', 'attendance.correct')->where('subject', (string) $attendance->id)->orderByDesc('id')->get(['id', 'changes']);

        return response()->json(['data' => [
            'employee' => $attendance->employee_snapshot, 'work_date' => $attendance->work_date,
            'clocks' => collect(['check-in' => 'check_in_at', 'check-out' => 'check_out_at'])->map(fn ($column, $action) => [
                'time' => $attendance->{$column},
                'source' => $attendance->clockSource($audits, $action, $attendance->effectiveEvent($events, $action)),
                'correction_id' => Access::admin($r->user()) ? $attendance->adminCorrection($audits, $action)?->id : null,
            ]),
            'cancel_correction_url' => route('attendance.corrections.cancel', $attendance),
            'events' => $events->map(fn ($event) => [
                'id' => $event->id, 'action' => $event->action, 'server_time' => $event->server_time,
                'latitude' => $event->latitude, 'longitude' => $event->longitude,
                'accuracy_m' => $event->accuracy_m, 'distance_m' => $event->distance_m,
                'location' => $event->location_snapshot, 'similarity_percent' => $event->face_result['similarity_percent'] ?? null,
                'effective' => $effectiveIds->contains($event->id),
                'photo_url' => $photoIds->has($event->id) ? route('attendance.photo', $event->id) : null,
            ]),
            'mapConfig' => ['apiKey' => config('hadir.google_maps_browser_key'), 'mapId' => config('hadir.google_maps_map_id')],
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function attendancePhoto(Request $r, AttendanceEvent $event, AttendancePhotoStore $photos): HttpResponse
    {
        $attendance = AttendanceSession::findOrFail($event->attendance_session_id);
        abort_if($r->user()->role === 'pegawai', 403);
        abort_unless(Access::scope(Office::withTrashed(), $r->user(), 'id')->whereKey($attendance->employee_snapshot['office_id'] ?? 0)->exists(), 404);
        $photo = $photos->read($event->id);
        abort_if($photo === null, 404);

        $response = response($photo, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        if ($r->boolean('thumbnail')) {
            $response->headers->set('Cache-Control', 'private, no-cache');
            $response->setEtag(hash('sha256', $photo));
            $response->isNotModified($r);
        }

        return $response;
    }

    public function officeLocations(Request $r, ReportService $reports, Office $office): Response
    {
        Access::office($r->user(), $office->id);

        return $this->index($r, $reports, 'offices')->with('editingOfficeId', $office->id);
    }

    public function leaveType(Request $r, ?int $id = null): RedirectResponse
    {
        abort_unless(Access::global($r->user()), 403);
        $types = DB::table('leave_types');
        if (is_string($r->input('breakdown_code'))) {
            $r->merge(['breakdown_code' => strtoupper(trim($r->input('breakdown_code'))) ?: null]);
        }
        $data = $r->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('leave_types')->ignore($id)],
            'breakdown_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z][A-Z0-9]{0,11}$/D', Rule::notIn(['H', 'A', 'LI', 'NCI', 'NCO', 'EI', 'EO']), Rule::unique('leave_types')->ignore($id)],
            'active' => 'required|boolean',
            'default_days' => 'sometimes|required|integer|between:0,366',
            'unlimited' => 'sometimes|required|boolean',
        ]);

        DB::transaction(function () use ($r, $id, $types, $data): void {
            if ($id === null) {
                $id = $types->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $types->where('id', $id);
                abort_unless($types->lockForUpdate()->first(), 404);
                $types->update([...$data, 'updated_at' => now()]);
            }
            Access::audit($r->user(), 'leave_type.save', (string) $id, $data);
        });

        return back()->with('success', 'Jenis cuti disimpan.');
    }

    private function requestData(Request $request, array $officeIds, string $page, array $filters): array
    {
        $search = trim($filters['q'] ?? '');
        $requests = EmployeeRequest::whereIn('office_id', $officeIds)
            ->with(['employee:id,user_id', 'approver:id,role'])
            ->when($request->filled('selected_request'), fn ($query) => $query->whereKey($request->integer('selected_request')))
            ->when($page === 'claims', fn ($query) => $query->where('type', 'klaim'))
            ->when($page === 'overtime', fn ($query) => $query->where('type', 'lembur'))
            ->when($page === 'requests', fn ($query) => $query->whereNotIn('type', ['klaim', 'lembur']))
            ->when($page === 'requests' && ! empty($filters['request_type']), fn ($query) => $query->where('type', $filters['request_type']))
            ->when($page === 'requests' && $search !== '', fn ($query) => $query->whereHas('employee',
                fn ($employee) => $employee->where(fn ($match) => $match->whereLike('name', '%'.$search.'%')->orWhereLike('nip', '%'.$search.'%'))))
            ->when(! empty($filters['from']), fn ($query) => $query->where('end_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($query) => $query->where('start_date', '<=', $filters['to']))
            ->when($request->status, fn ($query) => $query->where('status', $request->status));
        $actor = $request->user();
        $onlyBlocked = $page === 'requests' && ($filters['approval_blocked'] ?? false);
        $bulkApprovalIds = [];
        $blockedIds = [];
        if ($page === 'requests' && ! $request->filled('selected_request')
            && in_array($filters['status'] ?? null, [null, 'submitted'], true)) {
            $pending = (clone $requests)->where('status', 'submitted')->whereIn('type', self::BULK_APPROVAL_TYPES)
                ->with('employee:id,user_id,position')->orderBy('id')
                ->get(['id', 'office_id', 'employee_id', 'approver_id', 'type', 'start_date', 'duration', 'details']);
            $bulkApprovalIds = app(RequestService::class)->bulkApprovalCandidates($actor, $pending);
            $blockedIds = $pending->pluck('id')->diff($bulkApprovalIds)->all();
        }
        $rows = $requests->when($onlyBlocked, fn ($query) => $query->whereIntegerInRaw('id', $blockedIds))
            ->orderByDesc('id')->paginate(15)->withQueryString();
        $branchNames = DB::table('offices')->join('branches', 'branches.id', '=', 'offices.branch_id')
            ->whereIn('offices.id', $rows->getCollection()->pluck('office_id')->unique())
            ->where('offices.type', 'KK')->pluck('branches.name', 'offices.id');
        $rows->getCollection()->each(function (EmployeeRequest $item) use ($actor, $branchNames): void {
            $item->setAttribute('branch_name', $branchNames[$item->office_id] ?? null);
            $item->setAttribute('can_decide', $item->status === 'submitted' && $actor->can('decide', $item));
            $item->setAttribute('can_change_leave_type', $item->type === 'cuti' && $item->status === 'submitted' && $actor->can('changeLeaveType', $item));
        });
        $photos = app(EmployeePhotos::class);
        $employees = Employee::whereIn('office_id', $officeIds)->whereIn('id', $rows->getCollection()->pluck('employee_id'))->get(['id', 'name', 'nip']);
        $employees->each(function (Employee $employee) use ($photos): void {
            $version = $photos->version($employee);
            $employee->setAttribute('photo_url', $version === null ? null : route('employees.photo', ['employee' => $employee, 'v' => $version], absolute: false));
        });

        $leaveService = app(AnnualLeaveService::class);
        $leaveRequestsByYear = $rows->getCollection()->where('type', 'cuti')
            ->groupBy(fn (EmployeeRequest $item) => (int) substr($item->start_date, 0, 4));
        foreach ($leaveRequestsByYear as $year => $leaveRequests) {
            $balances = $leaveService->summariesByType($leaveRequests->pluck('employee_id')->unique()->all(), $year);
            foreach ($leaveRequests as $item) {
                $typeId = (int) ($item->details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID);
                $item->setAttribute('leave_balance', collect($balances[$item->employee_id] ?? [])->firstWhere('leave_type_id', $typeId));
            }
        }

        return [
            'rows' => $rows,
            'employees' => $employees,
            'actions' => DB::table('approval_actions')->whereIn('employee_request_id', EmployeeRequest::whereIn('office_id', $officeIds)->select('id'))
                ->orderBy('created_at')->orderBy('id')->get()->map(fn (object $action): array => [
                    ...(array) $action,
                    'created_at' => $action->created_at === null ? null : CarbonImmutable::parse($action->created_at, config('app.timezone'))->toIso8601String(),
                    'updated_at' => $action->updated_at === null ? null : CarbonImmutable::parse($action->updated_at, config('app.timezone'))->toIso8601String(),
                ]),
            'bulkApprovalIds' => $onlyBlocked ? [] : $bulkApprovalIds,
            'bulkApprovalBlockedCount' => count($blockedIds),
            'editableLeaveTypes' => $page === 'requests' && Access::admin($actor)
                ? DB::table('leave_types')->where('active', true)->orderBy('name')->get(['id', 'name', 'default_days', 'unlimited'])
                : [],
        ];
    }

    public function employeeDevices(Request $request, Employee $employee): JsonResponse
    {
        $admin = $request->user();
        Access::manage($admin);
        abort_unless(Access::scope(Employee::query(), $admin)->whereKey($employee->id)->exists(), 403);

        return response()->json(['data' => $this->employeeDeviceList($employee)])->header('Cache-Control', 'private, no-store');
    }

    public function updateEmployeeDevice(Request $request, Employee $employee, EmployeeDevice $device): JsonResponse
    {
        $admin = $request->user();
        Access::manage($admin);
        abort_unless(Access::scope(Employee::query(), $admin)->whereKey($employee->id)->exists(), 403);
        abort_unless($device->employee_id === $employee->id, 404);
        $request->validate(['active' => 'required|boolean']);
        $active = $request->boolean('active');

        return DB::transaction(function () use ($admin, $employee, $device, $active): JsonResponse {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless(Access::scope(Employee::query(), $admin)->whereKey($employee->id)->exists(), 403);
            $device = EmployeeDevice::where('employee_id', $employee->id)->lockForUpdate()->findOrFail($device->id);

            if ($device->active !== $active) {
                $device->update(['active' => $active]);
                if (! $active) {
                    User::find($employee->user_id)?->tokens()->whereJsonContains('abilities', 'mobile')->delete();
                }
                Access::audit($admin, 'employee_device.status_update', (string) $device->id, ['employee_id' => $employee->id, 'active' => $active]);
            }

            return response()->json(['data' => $this->employeeDeviceList($employee)]);
        });
    }

    public function resetEmployeeDevices(Request $request, Employee $employee): JsonResponse
    {
        $admin = $request->user();
        Access::manage($admin);
        abort_unless(Access::scope(Employee::query(), $admin)->whereKey($employee->id)->exists(), 403);
        $request->validate(['confirmed' => 'required|accepted']);

        return DB::transaction(function () use ($admin, $employee): JsonResponse {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless(Access::scope(Employee::query(), $admin)->whereKey($employee->id)->exists(), 403);
            $removed = EmployeeDevice::where('employee_id', $employee->id)->delete();
            $revoked = User::find($employee->user_id)?->tokens()->whereJsonContains('abilities', 'mobile')->delete() ?? 0;
            if ($removed > 0 || $revoked > 0) {
                Access::audit($admin, 'employee_device.reset', (string) $employee->id, ['removed' => $removed, 'sessions_revoked' => $revoked]);
            }

            return response()->json(['data' => []]);
        });
    }

    private function employeeDeviceList(Employee $employee): array
    {
        return EmployeeDevice::where('employee_id', $employee->id)->orderByDesc('updated_at')->orderByDesc('id')
            ->get(['id', 'name', 'device_id', 'platform', 'active'])->all();
    }

    private function settings(Request $r): array
    {
        Access::manage($r->user());
        $simpeg = app(SimpegService::class);

        return ['fcmStatus' => Access::admin($r->user()) && Access::global($r->user()) ? app(FcmStatus::class)->summary() : null, 'apnsStatus' => Access::admin($r->user()) && Access::global($r->user()) ? app(ApnsStatus::class)->summary() : null, 'applicationSettings' => [...app(ApplicationSettings::class)->values(), 'home_banners' => app(HomeBanners::class)->presentation()], 'canConfigureApplication' => Access::global($r->user()), 'users' => User::query()->when($r->user()->role !== 'super_admin', fn ($q) => $q->where('id', $r->user()->id))->get(['id', 'name', 'email', 'role', 'active', 'all_offices']), 'userOffices' => DB::table('user_offices')->when($r->user()->role !== 'super_admin', fn ($q) => $q->where('user_id', $r->user()->id))->get(), 'audit' => AuditLog::whereNotIn('action', FailedAccessAudit::ACTIONS)->when(! Access::global($r->user()), fn ($q) => $q->where('user_id', $r->user()->id))->orderByDesc('id')->limit(100)->get(), 'simpegSync' => $simpeg->status(), 'simpegSource' => $simpeg->driver(), 'simpegLiveInterval' => SimpegService::LIVE_INTERVAL_SECONDS, 'simpegSources' => $simpeg->availableSources(), 'face_configured' => (bool) config('hadir.face_url')];
    }

    public function updateSimpegSource(Request $request, SimpegService $simpeg): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $data = $request->validate(['driver' => ['required', Rule::in(array_keys($simpeg->availableSources()))]]);
        if (! $simpeg->availableSources()[$data['driver']]) {
            throw ValidationException::withMessages(['driver' => 'Lengkapi konfigurasi sumber SIMPEG di server sebelum mengaktifkannya.']);
        }
        $simpeg->saveDriver($request->user(), $data['driver']);

        return back()->with('success', $data['driver'] === SimpegService::LIVE_DRIVER
            ? 'Mode langsung aktif. Buka halaman Pegawai untuk memperbarui data dari SIMPEG.'
            : 'Sumber SIMPEG disimpan dan akan digunakan pada sinkronisasi berikutnya.');
    }

    public function updateApplicationSettings(Request $request, ApplicationSettings $settings): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $contacts = $request->input('support_contacts');
        if (is_array($contacts)) {
            foreach ($contacts as &$contact) {
                if (is_array($contact) && is_string($contact['phone'] ?? null)) {
                    $number = preg_replace('/[\s()+-]/', '', $contact['phone']);
                    $contact['phone'] = str_starts_with($number, '0') ? '62'.substr($number, 1) : $number;
                }
            }
            unset($contact);
            $request->merge(['support_contacts' => $contacts]);
        }
        $values = $request->validate([
            'token_days' => 'required|integer|between:1,3650',
            'attendance_cutoff_day' => 'sometimes|required|integer|between:1,31',
            'internal_api_new_days' => 'sometimes|required|integer|between:0,3650',
            'profile_illustration_enabled' => 'sometimes|required|boolean',
            'theme_colors' => 'required|array|list|min:1|max:3',
            'theme_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'login_colors' => 'required|array|list|min:1|max:3',
            'login_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sidebar_colors' => 'sometimes|required|array|list|min:1|max:3',
            'sidebar_colors.*' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sidebar_icon_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'support_contacts' => 'sometimes|array|list|max:10',
            'support_contacts.*' => 'required|array:name,phone',
            'support_contacts.*.name' => 'required|string|max:80',
            'support_contacts.*.phone' => ['required', 'string', 'regex:/^[1-9][0-9]{7,14}$/D', 'distinct'],
        ], [
            'support_contacts.*.name.required' => 'Isi nama layanan.',
            'support_contacts.*.phone.regex' => 'Masukkan nomor WhatsApp yang valid, misalnya 0812… atau +62812…',
            'support_contacts.*.phone.distinct' => 'Nomor WhatsApp sudah digunakan di daftar ini.',
        ]);
        $values['token_days'] = (int) $values['token_days'];
        if (isset($values['attendance_cutoff_day'])) {
            $values['attendance_cutoff_day'] = (int) $values['attendance_cutoff_day'];
        }
        $values['theme_colors'] = array_map('strtoupper', $values['theme_colors']);
        $values['login_colors'] = array_map('strtoupper', $values['login_colors']);
        if (isset($values['sidebar_colors'])) {
            $values['sidebar_colors'] = array_map('strtoupper', $values['sidebar_colors']);
        }
        if (array_key_exists('profile_illustration_enabled', $values)) {
            $values['profile_illustration_enabled'] = $request->boolean('profile_illustration_enabled');
        }
        $settings->save($request->user(), $values);

        return redirect()->route('admin.page', ['page' => 'settings'])->with('success', 'Pengaturan aplikasi berhasil disimpan.');
    }

    public function office(Request $r, ?Office $office = null): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate(['code' => 'required|digits:6|unique:offices,code,'.($office?->id ?? 'NULL'), 'name' => 'required|string|max:255', 'type' => 'required|in:KP,KW,KC,KK', 'branch_id' => 'exclude_unless:type,KK|nullable|exists:branches,id', 'address' => 'nullable|string|max:2000', 'active' => 'required|boolean']);
        if ($office) {
            Access::office($r->user(), $office->id);
        } else {
            abort_unless(Access::global($r->user()), 403);
        }
        $data['branch_id'] ??= null;
        if ($data['type'] === 'KC') {
            $data['branch_id'] = ($office?->type === 'KC' && $office->code === (string) $data['code'] ? $office->branch_id : null)
                ?? Branch::where('code', substr((string) $data['code'], 0, 3))->value('id');
        }
        $office ? $office->update($data) : $office = Office::create($data);
        Access::audit($r->user(), 'office.save', (string) $office->id, $data);

        return back()->with('success', 'Data kantor disimpan.');
    }

    public function updateOfficeStatus(Request $r, Office $office): RedirectResponse
    {
        Access::manage($r->user());
        Access::office($r->user(), $office->id);
        $data = $r->validate(['active' => 'required|boolean']);
        DB::transaction(function () use ($r, $office, $data): void {
            $office->update(['active' => $data['active']]);
            Access::audit($r->user(), 'office.status_update', (string) $office->id, ['active' => (bool) $data['active']]);
        });

        return back()->with('success', $data['active'] ? 'Kantor diaktifkan.' : 'Kantor dinonaktifkan. Titik kantor ini tidak dapat digunakan untuk absensi.');
    }

    public function deleteOffice(Request $r, Office $office): RedirectResponse
    {
        Access::manage($r->user());
        Access::office($r->user(), $office->id);
        DB::transaction(function () use ($r, $office): void {
            $locked = Office::whereKey($office->id)->lockForUpdate()->firstOrFail();
            if (Employee::where('office_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['office' => 'Kantor masih menjadi penempatan pegawai. Pindahkan pegawai sebelum menghapus kantor.']);
            }
            if ($locked->type === 'KC' && $locked->branch_id !== null && Office::where('type', 'KK')->where('branch_id', $locked->branch_id)->exists()) {
                throw ValidationException::withMessages(['office' => 'Cabang masih memiliki kantor kas. Pindahkan kantor kas sebelum menghapus cabang.']);
            }
            AttendanceLocation::where('office_id', $locked->id)->update(['active' => false]);
            $locked->update(['active' => false]);
            $locked->delete();
            Access::audit($r->user(), 'office.delete', (string) $locked->id, $locked->only(['code', 'name', 'type']));
        });

        return to_route('admin.page', ['page' => 'offices'])->with('success', 'Kantor dihapus dari daftar. Riwayat transaksi tetap tersimpan.');
    }

    public function location(Request $r, ?AttendanceLocation $location = null): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate(['office_id' => 'required|exists:offices,id', 'name' => 'required|string|max:255', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'radius_m' => 'required|integer|min:10|max:2000', 'active' => 'required|boolean']);
        Access::office($r->user(), (int) $data['office_id']);
        if ($location) {
            Access::office($r->user(), $location->office_id);
        }
        if ($location?->requires_review) {
            if ($data['active'] && ! $r->boolean('coordinates_confirmed')) {
                throw ValidationException::withMessages(['coordinates_confirmed' => 'Konfirmasi titik koordinat setelah memeriksa catatan sumber dan peta.']);
            }
            $data['requires_review'] = ! $r->boolean('coordinates_confirmed');
        }
        $location ? $location->update($data) : $location = AttendanceLocation::create($data);
        Access::audit($r->user(), 'location.save', (string) $location->id, $data);

        return to_route('admin.page', ['page' => 'offices'])->with('success', 'Titik absensi disimpan.')->with('saved_location_id', $location->id);
    }

    public function locationAssignmentOptions(Request $request): JsonResponse
    {
        Access::manage($request->user());
        $data = $request->validate(['office_ids' => 'required|array|list|min:1|max:500', 'office_ids.*' => 'required|integer|distinct|exists:offices,id']);
        foreach ($data['office_ids'] as $officeId) {
            Access::office($request->user(), $officeId);
        }

        return response()->json(['employees' => Employee::whereIn('office_id', $data['office_ids'])->where('active', true)
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'nip', 'office_id', 'position'])]);
    }

    public function assign(Request $r): RedirectResponse
    {
        Access::manage($r->user());
        $bulk = $r->routeIs('locations.bulk');
        $map = $bulk && $r->input('location_mode') === 'map';
        $data = $r->validate([
            'employee_ids' => 'required|array|list|min:1|max:5000', 'employee_ids.*' => 'required|integer|exists:employees,id|distinct',
            'location_mode' => $bulk ? 'required|in:existing,map' : 'exclude',
            'location_ids' => $map ? 'exclude' : 'required|array|list|min:1|max:100',
            'location_ids.*' => $map ? 'exclude' : 'required|integer|exists:attendance_locations,id|distinct',
            'map_location' => $map ? 'required|array:name,latitude,longitude,radius_m' : 'exclude',
            'map_location.name' => $map ? 'required|string|max:255' : 'exclude',
            'map_location.latitude' => $map ? 'required|numeric|between:-90,90' : 'exclude',
            'map_location.longitude' => $map ? 'required|numeric|between:-180,180' : 'exclude',
            'map_location.radius_m' => $map ? 'required|integer|between:10,2000' : 'exclude',
            'valid_from' => 'required|date_format:Y-m-d',
            'valid_until' => ($bulk ? 'required' : 'nullable').'|date_format:Y-m-d|after_or_equal:valid_from',
            'allow_check_in' => 'required|boolean', 'allow_check_out' => 'required|boolean', 'assignment_reason' => 'required|string|max:1000',
        ]);
        if (! $data['allow_check_in'] && ! $data['allow_check_out']) {
            throw ValidationException::withMessages(['allow_check_in' => 'Pilih izin Clock In atau Clock Out.']);
        }
        DB::transaction(function () use ($data, $r, $bulk, $map): void {
            $employees = Employee::whereIn('id', $data['employee_ids'])->orderBy('id')->lockForUpdate()->get();
            if ($employees->count() !== count($data['employee_ids'])) {
                throw ValidationException::withMessages(['employee_ids' => 'Daftar pegawai berubah. Muat ulang dan pilih kembali peserta.']);
            }
            if ($employees->contains(fn ($employee) => ! $employee->office_id)) {
                throw ValidationException::withMessages(['employee_ids' => 'Pegawai harus memiliki kantor penempatan sebelum ditugaskan.']);
            }
            foreach ($employees->pluck('office_id')->unique() as $officeId) {
                Access::office($r->user(), $officeId);
            }
            foreach ($employees as $employee) {
                if ($bulk && ! $employee->active) {
                    throw ValidationException::withMessages(['employee_ids' => 'Pegawai nonaktif tidak dapat ditugaskan. Muat ulang daftar pegawai.']);
                }
            }
            $officeIds = $employees->pluck('office_id')->unique();
            $activeOffices = Office::whereIn('id', $officeIds)->where('active', true)->count();
            if ($bulk && $activeOffices !== $officeIds->count()) {
                throw ValidationException::withMessages(['employee_ids' => 'Kantor penempatan pegawai harus aktif.']);
            }
            if ($map) {
                $location = AttendanceLocation::create([...$data['map_location'], 'office_id' => $employees->first()->office_id,
                    'assignment_only' => true, 'active' => true, 'requires_review' => false, 'timezone' => 'Asia/Jakarta']);
                $locationIds = [$location->id];
            } else {
                $locations = AttendanceLocation::whereIn('id', $data['location_ids'])->orderBy('id')->lockForUpdate()->get();
                if ($locations->count() !== count($data['location_ids'])) {
                    throw ValidationException::withMessages(['location_ids' => 'Daftar lokasi berubah. Pilih kembali titik penugasan.']);
                }
                foreach ($locations as $location) {
                    Access::office($r->user(), $location->office_id);
                    if (! $location->active || $location->requires_review || ! Office::whereKey($location->office_id)->where('active', true)->exists()
                        || ($bulk && $location->assignment_only)) {
                        throw ValidationException::withMessages(['location_ids' => 'Pilih titik kantor yang aktif dan telah disetujui.']);
                    }
                }
                $locationIds = $locations->pluck('id')->all();
            }
            foreach ($employees as $employee) {
                foreach ($locationIds as $locationId) {
                    $overlap = LocationAssignment::where('employee_id', $employee->id)->where('attendance_location_id', $locationId)
                        ->where('valid_from', '<=', $data['valid_until'] ?? '9999-12-31')
                        ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $data['valid_from']))->exists();
                    if ($overlap) {
                        throw ValidationException::withMessages(['location_ids' => 'Penugasan lokasi bertumpang tindih untuk '.$employee->name.'.']);
                    }
                    LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $locationId,
                        'valid_from' => $data['valid_from'], 'valid_until' => $data['valid_until'] ?? null,
                        'allow_check_in' => $data['allow_check_in'], 'allow_check_out' => $data['allow_check_out'],
                        'assigned_by' => $r->user()->id, 'assignment_reason' => $data['assignment_reason']]);
                }
            }
            Access::audit($r->user(), 'location.assign', 'bulk', [...$data, 'location_ids' => $locationIds]);
        });

        return back()->with('success', 'Penugasan lokasi disimpan.');
    }

    public function updateEmployeeLocations(Request $r, Employee $employee): RedirectResponse
    {
        Access::manage($r->user());
        Access::office($r->user(), $employee->office_id);
        $data = $r->validate([
            'assignment_ids' => 'present|array|max:100', 'replace_defaults' => 'sometimes|boolean', 'assignment_ids.*' => 'required|integer|distinct',
            'location_ids' => 'required|array|min:1|max:100', 'location_ids.*' => 'required|integer|exists:attendance_locations,id|distinct',
            'valid_from' => 'required|date_format:Y-m-d', 'valid_until' => 'nullable|date_format:Y-m-d|after_or_equal:valid_from',
            'allow_check_in' => 'required|boolean', 'allow_check_out' => 'required|boolean', 'assignment_reason' => 'required|string|max:1000',
        ], [
            'location_ids.required' => 'Pilih minimal satu lokasi absensi.',
            'location_ids.*.exists' => 'Salah satu lokasi sudah tidak tersedia. Pilih ulang lokasi absensi.',
            'valid_from.required' => 'Pilih tanggal mulai penugasan.',
            'valid_until.after_or_equal' => 'Tanggal berakhir harus sama dengan atau sesudah tanggal mulai.',
            'assignment_reason.required' => 'Isi alasan penugasan.',
        ]);
        if (! $data['allow_check_in'] && ! $data['allow_check_out']) {
            throw ValidationException::withMessages(['allow_check_in' => 'Pilih izin Clock In atau Clock Out.']);
        }
        DB::transaction(function () use ($r, $employee, $data): void {
            $locked = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            Access::office($r->user(), $locked->office_id);
            $assignments = LocationAssignment::where('employee_id', $locked->id)->whereIn('id', $data['assignment_ids'])->lockForUpdate()->get();
            abort_unless($assignments->count() === count($data['assignment_ids']), 404);
            $today = today('Asia/Jakarta')->toDateString();
            foreach ($assignments as $assignment) {
                Access::office($r->user(), AttendanceLocation::findOrFail($assignment->attendance_location_id)->office_id);
                if ($assignment->valid_until !== null && $assignment->valid_until < $today) {
                    throw ValidationException::withMessages(['assignment_ids' => 'Penugasan sudah berakhir. Muat ulang data pegawai.']);
                }
            }
            $selectedIds = array_map('intval', $data['location_ids']);
            $defaultIds = ! empty($data['replace_defaults']) && $locked->office_id !== null
                ? AttendanceLocation::where('office_id', $locked->office_id)->where('assignment_only', false)->pluck('id')->all()
                : [];
            $targetIds = array_values(array_unique([...$selectedIds, ...$defaultIds]));
            $points = AttendanceLocation::whereIn('id', $targetIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $activeOfficeIds = Office::whereIn('id', $points->pluck('office_id')->unique())->where('active', true)->pluck('id');
            foreach ($targetIds as $id) {
                $point = $points->get($id);
                if ($point === null) {
                    throw ValidationException::withMessages(['location_ids' => 'Daftar lokasi berubah. Muat ulang dan pilih kembali titik absensi.']);
                }
                Access::office($r->user(), $point->office_id);
                if (in_array($id, $selectedIds, true) && (! $point->active || $point->requires_review || ! $activeOfficeIds->contains($point->office_id))) {
                    throw ValidationException::withMessages(['location_ids' => 'Titik '.$point->name.' belum bisa dipakai. Pilih titik aktif yang sudah disetujui pada kantor aktif.']);
                }
                $overlap = LocationAssignment::where('employee_id', $locked->id)->whereNotIn('id', $data['assignment_ids'])
                    ->where('attendance_location_id', $id)->where('valid_from', '<=', $data['valid_until'] ?? '9999-12-31')
                    ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $data['valid_from']))->exists();
                if ($overlap) {
                    throw ValidationException::withMessages(['location_ids' => 'Lokasi sudah digunakan pada penugasan lain dalam periode tersebut.']);
                }
            }
            $values = collect($data)->only(['valid_from', 'valid_until', 'allow_check_in', 'allow_check_out', 'assignment_reason'])->all();
            $values['valid_until'] ??= null;
            foreach ($targetIds as $id) {
                $assignment = $assignments->firstWhere('attendance_location_id', $id);
                $selected = in_array($id, $selectedIds, true);
                $pointValues = $selected ? $values : [...$values, 'allow_check_in' => false, 'allow_check_out' => false];
                if ($assignment) {
                    $assignment->update($pointValues);
                } elseif (! in_array($id, $defaultIds) || ! $selected || ! $values['allow_check_in'] || ! $values['allow_check_out']) {
                    LocationAssignment::create([...$pointValues, 'employee_id' => $locked->id, 'attendance_location_id' => $id, 'assigned_by' => $r->user()->id]);
                }
            }
            foreach ($assignments->whereNotIn('attendance_location_id', $targetIds) as $removed) {
                if ($removed->valid_from > $today) {
                    app(StorageManager::class)->archiveAssignment($removed, (int) $locked->office_id, $locked->name);
                    $removed->delete();
                } else {
                    $removed->update(['valid_until' => today('Asia/Jakarta')->subDay()->toDateString()]);
                }
            }
            Access::audit($r->user(), 'location.update', (string) $locked->id, $data);
        });

        return back()->with('success', 'Lokasi pegawai diperbarui.');
    }

    public function revokeAssignment(Request $r, LocationAssignment $assignment): RedirectResponse
    {
        Access::manage($r->user());
        Access::office($r->user(), Employee::findOrFail($assignment->employee_id)->office_id);
        $assignment->update(['valid_until' => today('Asia/Jakarta')->subDay()->toDateString()]);
        Access::audit($r->user(), 'location.revoke', (string) $assignment->id);

        return back()->with('success', 'Akses lokasi dicabut.');
    }

    public function changeRequestLeaveType(Request $r, EmployeeRequest $request, RequestService $service): RedirectResponse
    {
        $data = $r->validate(['leave_type_id' => ['required', 'integer', 'min:1']]);
        $service->changeLeaveType($r->user(), $request, (int) $data['leave_type_id']);

        return back()->with('success', 'Jenis cuti pengajuan diperbarui.');
    }

    public function decide(Request $r, EmployeeRequest $request, RequestService $service): RedirectResponse
    {
        $data = $r->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:2000']);
        $result = $service->decide($r->user(), $request, $data['decision'], $data['note'] ?? null);

        if ($result->status === 'submitted') {
            return back()->with('success', 'Tahap persetujuan disimpan. Pengajuan diteruskan ke approver berikutnya.');
        }

        return back()->with('success', $request->type === 'koreksi' && $data['decision'] === 'approved' ? 'Pengajuan absensi diterapkan ke laporan kehadiran.' : 'Keputusan pengajuan disimpan.');
    }

    public function approveAllRequests(Request $request, RequestService $service): RedirectResponse
    {
        $actor = $request->user();
        abort_if($actor->role === 'pegawai', 403);
        $data = $request->validate([
            'confirmed' => 'accepted',
            'request_ids' => 'required|array|list',
            'request_ids.*' => 'required|integer|min:1|distinct',
        ]);

        $approved = 0;
        $issues = [];
        $skipped = count($data['request_ids']);
        $items = Access::scope(EmployeeRequest::query(), $actor)
            ->whereIn('type', self::BULK_APPROVAL_TYPES)
            ->where('status', 'submitted')
            ->whereIntegerInRaw('id', $data['request_ids'])
            ->lazyById(100);

        foreach ($items as $item) {
            if ($item->type === 'koreksi' && isset($item->details['adjust_recorded_clock'])) {
                $issues[] = 'Koreksi jam yang sudah tercatat perlu ditinjau satu per satu.';
                $skipped--;

                continue;
            }
            try {
                $service->decide($actor, $item, 'approved', null);
                $approved++;
                $skipped--;
            } catch (ValidationException $error) {
                $issues[] = $error->getMessage();
                $skipped--;
            } catch (HttpResponseException $error) {
                $issues[] = $error->getResponse()->getData(true)['error']['message'];
                $skipped--;
            } catch (AuthorizationException|ModelNotFoundException) {
                continue;
            }
        }

        $response = back();
        if ($approved > 0) {
            $response->with('success', "{$approved} pengajuan berhasil disetujui.");
        }
        if ($skipped > 0 || $issues !== []) {
            $warning = $skipped > 0 ? "{$skipped} pengajuan dilewati karena status atau aksesnya tidak sesuai." : '';
            if ($issues !== []) {
                $warning .= ' '.count($issues).' pengajuan masih menunggu. '.implode(' ', array_unique($issues));
            }
            $response->with('warning', trim($warning));
        }

        return $response;
    }

    public function shift(Request $r, ?Shift $shift = null): RedirectResponse
    {
        Access::manage($r->user());
        abort_if($shift?->assignment_only, 404);
        if ($shift && ! $r->filled('daily_times')) {
            Log::warning('Penyimpanan jadwal ditolak: jam harian tidak terkirim.', [
                'shift_id' => $shift->id,
                'user_id' => $r->user()->id,
                'method' => $r->method(),
                'content_type' => $r->header('Content-Type'),
            ]);
            throw ValidationException::withMessages([
                'daily_times' => 'Jam harian tidak terkirim. Muat ulang halaman dengan Ctrl + Shift + R, lalu simpan kembali. Jika masih gagal, hubungi administrator untuk memeriksa request jadwal.',
            ]);
        }
        try {
            $data = $r->validate(['name' => 'required|string|max:100', 'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i|different:start_time', 'grace_minutes' => 'required|integer|min:0|max:120', 'weekdays' => 'sometimes|required|array|min:1|max:7', 'weekdays.*' => 'required|integer|between:1,7|distinct', 'activate_all' => 'sometimes|boolean']);
            $daily = $r->validate([
                'daily_times' => 'sometimes|nullable|array:1,2,3,4,5,6,7',
                'daily_times.*' => 'required|array:start_time,end_time,grace_minutes',
                'daily_times.*.start_time' => 'required|date_format:H:i',
                'daily_times.*.end_time' => 'required|date_format:H:i|different:daily_times.*.start_time',
                'daily_times.*.grace_minutes' => 'required|integer|min:0|max:120',
            ]);
            $data = [...$data, ...$daily];
        } catch (ValidationException $exception) {
            Log::warning('Penyimpanan jadwal ditolak: validasi jam kerja gagal.', ['shift_id' => $shift?->id, 'errors' => $exception->errors()]);
            throw $exception;
        }
        if (array_key_exists('daily_times', $data) && ! Schema::hasColumn('shifts', 'daily_times')) {
            throw ValidationException::withMessages(['daily_times' => 'Jam harian belum dapat disimpan. Jalankan php artisan migrate --force pada server, lalu simpan kembali.']);
        }
        if (! empty($data['daily_times'])) {
            foreach ($data['weekdays'] ?? [1, 2, 3, 4, 5] as $weekday) {
                if (! isset($data['daily_times'][$weekday])) {
                    throw ValidationException::withMessages(['daily_times' => 'Isi jam kerja untuk setiap hari yang dipilih.']);
                }
            }
        }
        if ($r->boolean('activate_all')) {
            abort_unless(Access::global($r->user()), 403);
        }
        $activate = $r->boolean('activate_all');
        unset($data['activate_all']);
        $data['weekdays'] = array_map('intval', $data['weekdays'] ?? [1, 2, 3, 4, 5]);
        DB::transaction(function () use ($r, $shift, $data, $activate) {
            $shift ? $shift->update($data) : $shift = Shift::create($data);
            $shift->refresh();
            if (isset($data['daily_times']) && $shift->daily_times != $data['daily_times']) {
                Log::error('Penyimpanan jadwal gagal: jam harian berbeda setelah dibaca ulang.', ['shift_id' => $shift->id]);
                throw ValidationException::withMessages(['daily_times' => 'Jam harian gagal tersimpan. Periksa konfigurasi database dan log server.']);
            }
            if ($activate) {
                app(WorkCalendarService::class)->activate($r->user(), $shift);
            }
            Access::audit($r->user(), 'shift.save', (string) $shift->id, $data);
        });

        return back()->with('success', $activate ? 'Jadwal mingguan aktif untuk seluruh pegawai mulai hari ini.' : 'Pola jadwal disimpan.');
    }

    public function deleteShift(Request $r, Shift $shift): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::global($r->user()), 403);
        DB::transaction(function () use ($r, $shift): void {
            DB::table('shifts')->orderBy('id')->lockForUpdate()->get();
            $locked = Shift::findOrFail($shift->id);
            abort_if($locked->assignment_only, 404);
            $active = DB::table('weekly_schedule_activations')->where('effective_from', '<=', today('Asia/Jakarta')->toDateString())->orderByDesc('effective_from')->first();
            if ($active && (int) $active->shift_id === $locked->id) {
                throw ValidationException::withMessages(['shift' => 'Pola yang sedang aktif tidak dapat dihapus. Aktifkan pola lain terlebih dahulu.']);
            }
            if (DB::table('weekly_schedule_activations')->where('shift_id', $locked->id)->where('effective_from', '>', today('Asia/Jakarta')->toDateString())->exists()) {
                throw ValidationException::withMessages(['shift' => 'Pola sudah dijadwalkan untuk aktif. Ubah jadwal aktivasi sebelum menghapusnya.']);
            }
            $locked->delete();
            Access::audit($r->user(), 'shift.delete', (string) $locked->id, ['name' => $locked->name]);
        });

        return to_route('admin.page', ['page' => 'schedules'])->with('success', 'Pola kerja dihapus.');
    }

    public function syncHolidays(Request $r, NationalHolidayService $holidays): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::global($r->user()), 403);
        $data = $r->validate(['year' => 'required|integer|between:2020,2100', 'force' => 'sometimes|boolean']);
        $ok = $holidays->sync((int) $data['year'], $r->boolean('force'));

        return back()->with($ok ? 'success' : 'warning', $ok ? 'Hari libur nasional berhasil diperbarui.' : 'Sumber hari libur belum tersedia. Data terakhir tetap ditampilkan; coba kembali nanti.');
    }

    public function updateFlexiblePositions(Request $request, WorkCalendarService $calendar): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $settings = $calendar->flexiblePositionSettings();
        $current = array_column($settings['rules'], null, 'position');
        $available = Rule::in(array_column($settings['options'], 'value'));
        if ($request->has('rules')) {
            $data = $request->validate([
                'rules' => ['present', 'array', 'list'],
                'rules.*' => ['array:position,weekdays,overnight_checkout'],
                'rules.*.position' => ['required', 'string', 'distinct', $available],
                'rules.*.weekdays' => ['required', 'array', 'list', 'min:1', 'max:7'],
                'rules.*.weekdays.*' => ['required', 'integer', 'between:1,7'],
                'rules.*.overnight_checkout' => ['sometimes', 'boolean'],
            ], [
                'rules.*.position.in' => 'Pilih jabatan yang tersedia dari SIMPEG.',
                'rules.*.weekdays.required' => 'Pilih minimal satu hari kerja untuk setiap jabatan.',
            ]);
            $rules = $data['rules'];
        } else {
            $data = $request->validate([
                'positions' => ['present', 'array', 'list'],
                'positions.*' => ['string', 'distinct', $available],
            ], ['positions.*.in' => 'Pilih jabatan yang tersedia dari SIMPEG.']);
            $rules = array_map(fn (string $position) => [
                'position' => $position, 'weekdays' => $current[$position]['weekdays'] ?? WorkCalendarService::ALL_WEEKDAYS,
            ], $data['positions']);
        }
        foreach ($rules as &$rule) {
            if ($rule['position'] === AttendanceService::OVERNIGHT_POSITION) {
                $rule['overnight_checkout'] = (bool) ($rule['overnight_checkout'] ?? $current[$rule['position']]['overnight_checkout'] ?? true);
            }
        }
        unset($rule);
        $calendar->saveFlexiblePositions($request->user(), $rules);

        return back()->with('success', 'Jabatan dengan akses absen 24 jam berhasil disimpan.');
    }

    public function schedule(Request $r, WorkCalendarService $calendar): RedirectResponse
    {
        Access::manage($r->user());
        $r->mergeIfMissing(['assignment_target' => 'employees']);
        $data = $r->validate([
            'assignment_target' => ['required', Rule::in(['employees', 'positions'])],
            'employee_ids' => ['exclude_unless:assignment_target,employees', 'required', 'array', 'list', 'min:1'],
            'employee_ids.*' => ['exclude_unless:assignment_target,employees', 'bail', 'integer', 'distinct', 'exists:employees,id'],
            'positions' => ['exclude_unless:assignment_target,positions', 'required', 'array', 'list', 'min:1'],
            'positions.*' => ['exclude_unless:assignment_target,positions', 'required', 'string', 'max:255', 'distinct'],
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.now()->addYear()->toDateString()],
            'weekdays_only' => ['required', 'boolean'],
        ], ['employee_ids.required' => 'Pilih setidaknya satu pegawai.', 'positions.required' => 'Pilih setidaknya satu jabatan.']);
        $calendar->assignSpecialSchedule($r->user(), $data);

        return back()->with('success', 'Jadwal kerja disimpan.');
    }

    public function customSchedule(Request $request, WorkCalendarService $calendar): RedirectResponse
    {
        Access::manage($request->user());
        $flexible = $request->boolean('flexible');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'employee_ids' => ['required', 'array', 'list', 'min:1'],
            'employee_ids.*' => ['required', 'integer', 'distinct', 'exists:employees,id'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.now()->addYear()->toDateString()],
            'overnight_checkout' => ['sometimes', 'boolean'],
            'flexible' => ['sometimes', 'boolean'],
            'days' => ['required', 'array', 'list', 'min:1', 'max:7'],
            'days.*' => ['required', 'array:weekday,start_time,end_time,grace_minutes'],
            'days.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'days.*.start_time' => [Rule::excludeIf($flexible), 'required', 'date_format:H:i'],
            'days.*.end_time' => [Rule::excludeIf($flexible), 'required', 'date_format:H:i', 'different:days.*.start_time'],
            'days.*.grace_minutes' => [Rule::excludeIf($flexible), 'required', 'integer', 'between:0,120'],
        ], ['employee_ids.required' => 'Pilih minimal satu pegawai.', 'days.required' => 'Pilih minimal satu hari kerja.']);
        $customTimes = [];
        foreach ($data['days'] as $day) {
            $customTimes[(int) $day['weekday']] = [
                ...($flexible
                    ? ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'grace_minutes' => 0, 'flexible' => true]
                    : ['start_time' => $day['start_time'], 'end_time' => $day['end_time'], 'grace_minutes' => (int) $day['grace_minutes']]),
                ...($flexible || array_key_exists('overnight_checkout', $data) ? ['overnight_checkout' => (bool) ($data['overnight_checkout'] ?? false)] : []),
            ];
        }
        ksort($customTimes);
        $calendar->assignCustomSchedule($request->user(), $data, $customTimes);

        return back()->with('success', 'Jadwal khusus pegawai disimpan.');
    }

    public function stopCustomSchedule(Request $request, int $assignment, WorkCalendarService $calendar): RedirectResponse
    {
        Access::manage($request->user());
        $calendar->stopCustomSchedule($request->user(), $assignment);

        return back()->with('success', 'Penugasan jadwal khusus dihentikan.');
    }

    public function deleteDailySchedule(Request $request, WorkSchedule $schedule): RedirectResponse
    {
        $actor = $request->user();
        Access::manage($actor);
        DB::transaction(function () use ($actor, $schedule): void {
            Access::scope(Employee::query(), $actor)->lockForUpdate()->findOrFail($schedule->employee_id);
            $locked = WorkSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_if($locked->work_date < today('Asia/Jakarta')->toDateString(), 422, 'Riwayat jadwal yang sudah berlalu tidak dapat dihapus.');
            $locked->delete();
            Access::audit($actor, 'schedule.daily.delete', (string) $locked->id, $locked->only(['employee_id', 'work_date', 'shift_id']));
        });

        return back()->with('success', 'Penugasan pada tanggal ini dihapus.');
    }

    public function holiday(Request $r): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate(['date' => 'required|date_format:Y-m-d', 'name' => 'required|string|max:255']);
        DB::table('holidays')->updateOrInsert(['date' => $data['date']], [...$data, 'source' => null, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Hari libur disimpan.');
    }

    public function leaveBalance(Request $r, Employee $employee): JsonResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        Access::office($r->user(), $employee->office_id);
        $data = $r->validate(['year' => 'nullable|integer|between:2020,2100', 'by_type' => 'sometimes|boolean']);
        $year = (int) ($data['year'] ?? now('Asia/Jakarta')->format('Y'));
        $leave = app(AnnualLeaveService::class);
        $balances = $r->boolean('by_type') ? $leave->summariesByType([$employee->id], $year) : $leave->summaries([$employee->id], $year);

        return response()->json(['data' => $balances[$employee->id]])->header('Cache-Control', 'private, no-store');
    }

    public function balance(Request $r, Employee $employee): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate([
            'year' => 'required|integer|between:2020,2100',
            'days' => 'required|integer|between:0,366',
            'leave_type_id' => 'sometimes|required|integer|exists:leave_types,id',
        ]);
        Access::office($r->user(), $employee->office_id);
        app(AnnualLeaveService::class)->setGrant(
            $r->user(), $employee, (int) $data['year'], (int) $data['days'],
            (int) ($data['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID),
        );

        return back()->with('success', 'Saldo cuti disimpan.');
    }

    public function document(Request $r): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate(['title' => 'required|string|max:255', 'office_id' => 'nullable|exists:offices,id', 'employee_id' => 'nullable|integer|exists:employees,id', 'file' => 'required|file|mimes:pdf,jpg,jpeg,png,docx,xlsx|max:10240']);
        if (! empty($data['employee_id'])) {
            $employee = Access::scope(Employee::query(), $r->user())->findOrFail($data['employee_id']);
            $data['office_id'] = $employee->office_id;
        } elseif (! empty($data['office_id'])) {
            Access::office($r->user(), (int) $data['office_id']);
        } else {
            abort_unless(Access::global($r->user()), 403);
        }
        $file = $r->file('file');
        DB::transaction(function () use ($data, $file, $r): void {
            $document = Document::create(['employee_id' => $data['employee_id'] ?? null, 'title' => $data['title'], 'office_id' => $data['office_id'] ?? null, 'path' => $file->store('documents', 'local'), 'original_name' => $file->getClientOriginalName(), 'uploaded_by' => $r->user()->id]);
            app(NotificationBroadcasts::class)->publish('document', $document->id);
        });

        return back()->with('success', 'Dokumen diunggah ke penyimpanan privat.');
    }

    public function download(Request $r, Document $document): StreamedResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        if ($document->employee_id) {
            abort_unless(Access::scope(Employee::query(), $r->user())->whereKey($document->employee_id)->exists(), 403);
        } elseif ($document->office_id) {
            Access::office($r->user(), $document->office_id);
        }

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    public function deleteDocument(Request $request, Document $document): RedirectResponse
    {
        $actor = $request->user();
        Access::manage($actor);
        DB::transaction(function () use ($actor, $document): void {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
            if ($locked->employee_id) {
                abort_unless(Access::scope(Employee::query(), $actor)->whereKey($locked->employee_id)->exists(), 403);
            } elseif ($locked->office_id) {
                Access::office($actor, $locked->office_id);
            } else {
                abort_unless(Access::global($actor), 403);
            }

            $locked->delete();
            Access::audit($actor, 'document.delete', (string) $locked->id, [
                'title' => $locked->title, 'office_id' => $locked->office_id, 'employee_id' => $locked->employee_id,
            ]);
            if (! Storage::disk('local')->delete($locked->path)) {
                Log::warning('File dokumen gagal dihapus.', ['document_id' => $locked->id]);
                throw ValidationException::withMessages(['operation' => 'Berkas belum berhasil dihapus. Silakan coba lagi.']);
            }
        });

        return back()->with('success', 'Dokumen dan berkasnya berhasil dihapus.');
    }

    public function requestAttachment(Request $r, EmployeeRequest $request, ?int $index = null): HttpResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        Access::office($r->user(), $request->office_id);
        $file = $request->fileForDownload($index);
        if ($r->has('file')) {
            $fingerprint = $r->query('file');
            abort_unless(is_string($fingerprint), 404);
            $file = app(StorageManager::class)->findRequestFile($request, $fingerprint);
        }
        abort_unless($file, 404);

        $storage = app(StorageManager::class);

        return $r->boolean('thumbnail')
            ? $storage->requestThumbnail($r, $file['path'])
            : $storage->requestFileResponse($file, $r->boolean('preview'));
    }

    public function announcement(Request $r): RedirectResponse
    {
        Access::manage($r->user());
        $data = $r->validate(['title' => 'required|string|max:255', 'body' => 'required|string|max:10000', 'office_id' => 'nullable|exists:offices,id']);
        if (! empty($data['office_id'])) {
            Access::office($r->user(), (int) $data['office_id']);
        } else {
            abort_unless(Access::global($r->user()), 403);
        }
        DB::transaction(function () use ($data, $r): void {
            $announcement = Announcement::create([...$data, 'created_by' => $r->user()->id]);
            app(NotificationBroadcasts::class)->publish('announcement', $announcement->id);
        });

        return back()->with('success', 'Pengumuman diterbitkan.');
    }

    public function deleteAnnouncement(Request $request, Announcement $announcement): RedirectResponse
    {
        $actor = $request->user();
        Access::manage($actor);
        DB::transaction(function () use ($actor, $announcement): void {
            $locked = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
            if ($locked->office_id) {
                Access::office($actor, $locked->office_id);
            } else {
                abort_unless(Access::global($actor), 403);
            }
            $locked->delete();
            Access::audit($actor, 'announcement.delete', (string) $locked->id, [
                'title' => $locked->title, 'office_id' => $locked->office_id,
            ]);
        });

        return back()->with('success', 'Pengumuman berhasil dihapus.');
    }

    public function user(Request $r): RedirectResponse
    {
        Access::manage($r->user());
        $customRole = $this->resolveAdminRole($r);
        $roles = $r->user()->role === 'super_admin' ? ['admin', 'admin_sdm'] : ['admin'];
        abort_if($r->has('role') && ! in_array($r->input('role'), $roles, true), 403);
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:100|alpha_dash|unique:users,username',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:12|max:128|confirmed',
            'role' => ['sometimes', 'required', Rule::in($roles)],
        ]);
        DB::transaction(function () use ($data, $r, $customRole): void {
            $user = User::create([
                'name' => $data['name'], 'username' => $data['username'],
                'email' => $data['email'], 'password' => $data['password'],
                'role' => $data['role'] ?? 'admin', 'admin_role_id' => $customRole, 'active' => true, 'all_offices' => Access::global($r->user()),
            ]);
            if (! $user->all_offices) {
                foreach (Access::officeIds($r->user()) as $officeId) {
                    DB::table('user_offices')->insert(['user_id' => $user->id, 'office_id' => $officeId]);
                }
            }
            Access::audit($r->user(), 'user.create', (string) $user->id, ['name' => $user->name, 'role' => $user->role]);
        });

        return back()->with('success', 'Akun admin dibuat.');
    }

    private function authorizeUserEditing(User $actor, User $user): void
    {
        Access::manage($actor);
        abort_unless(in_array($user->role, ['super_admin', 'admin_sdm', 'admin'], true), 403);
        abort_unless($actor->id === $user->id || $actor->role === 'super_admin' || ($user->role === 'admin' && (
            Access::global($actor) || AuditLog::where('user_id', $actor->id)->where('action', 'user.create')->where('subject', (string) $user->id)->exists()
        )), 403);
    }

    public function updateUser(Request $r, User $user): RedirectResponse
    {
        $this->authorizeUserEditing($r->user(), $user);
        abort_if($r->hasAny(['all_offices', 'active']), 403);
        $customRole = null;
        if ($r->has('role')) {
            abort_unless($r->user()->role === 'super_admin' && $user->role !== 'super_admin', 403);
            $customRole = $this->resolveAdminRole($r);
        }
        if ($r->has('role')) {
            abort_unless($r->user()->role === 'super_admin' && $user->role !== 'super_admin'
                && in_array($r->input('role'), ['admin', 'admin_sdm'], true), 403);
        }
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'username' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['sometimes', 'required', Rule::in(['admin', 'admin_sdm'])],
        ]);
        if (array_key_exists('role', $data)) {
            $data['admin_role_id'] = $customRole;
        }
        DB::transaction(function () use ($r, $user, $data): void {
            $user->update($data);
            Access::audit($r->user(), 'user.update', (string) $user->id, $data);
        });

        return back()->with('success', 'Data pengguna diperbarui.');
    }

    public function storeAdminRole(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::notIn(['Super Admin', 'Admin SDM', 'Admin pemantau', 'super_admin', 'admin_sdm', 'admin', 'pegawai']), Rule::unique('admin_roles')],
            'base_role' => ['required', Rule::in(['admin', 'admin_sdm'])],
        ]);
        DB::transaction(function () use ($request, $data): void {
            $id = DB::table('admin_roles')->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);
            Access::audit($request->user(), 'role.create', (string) $id, $data);
        });

        return back()->with('success', 'Role baru berhasil ditambahkan.');
    }

    private function resolveAdminRole(Request $request): ?int
    {
        if (! is_string($request->input('role')) || ! preg_match('/^custom:([0-9]+)$/D', $request->input('role'), $matches)) {
            return null;
        }
        $role = DB::table('admin_roles')->where('id', (int) $matches[1])->first();
        abort_unless($role && in_array($role->base_role, $request->user()->role === 'super_admin' ? ['admin', 'admin_sdm'] : ['admin'], true), 403);
        $request->merge(['role' => $role->base_role]);

        return $role->id;
    }

    public function updateUserPassword(Request $r, User $user): RedirectResponse
    {
        $this->authorizeUserEditing($r->user(), $user);
        $self = $r->user()->id === $user->id;
        $rules = ['password' => 'required|string|min:12|max:128|confirmed'];
        if ($self) {
            $rules['current_password'] = 'required|string|current_password';
        }
        $data = $r->validate($rules);
        DB::transaction(function () use ($r, $user, $data, $self): void {
            $user->forceFill(['password' => $data['password'], 'remember_token' => null])->save();
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)
                ->when($self, fn ($query) => $query->where('id', '!=', $r->session()->getId()))->delete();
            Access::audit($r->user(), 'user.password_update', (string) $user->id);
        });
        if ($self) {
            $r->session()->regenerate();
        }

        return back()->with('success', 'Password pengguna diperbarui. Sesi login lainnya telah diakhiri.');
    }

    public function toggleUser(Request $r, User $user): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless($user->role === 'admin', 403);
        abort_unless(Access::global($r->user()) || AuditLog::where('user_id', $r->user()->id)->where('action', 'user.create')->where('subject', (string) $user->id)->exists(), 403);
        abort_if($user->id === $r->user()->id, 422, 'Tidak bisa menonaktifkan akun sendiri.');
        $user->update(['active' => ! $user->active]);
        if (! $user->active) {
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Access::audit($r->user(), 'user.toggle', (string) $user->id, ['active' => $user->active]);

        return back()->with('success', 'Status akun diperbarui.');
    }

    public function sync(Request $r, SimpegService $service): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::global($r->user()), 403, 'Sinkronisasi SIMPEG memerlukan akses seluruh kantor.');
        try {
            $count = $service->sync();
        } catch (\Throwable $e) {
            return back()->withErrors(['simpeg' => 'Sinkronisasi gagal. Periksa koneksi SIMPEG dan kesesuaian kode kantor.']);
        }
        Access::audit($r->user(), 'simpeg.sync', (string) $count);

        return back()->with('success', $count.' pegawai disinkronkan dari SIMPEG.');
    }

    public function employeePhoto(Request $r, Employee $employee, EmployeePhotos $photos): StreamedResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        abort_unless(Access::scope(Employee::query(), $r->user())->whereKey($employee->id)->exists(), 404);

        return $photos->response($employee);
    }

    public function resetEmployeeFace(Request $request, Employee $employee, FaceEnrollmentService $faces): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::scope(Employee::query(), $request->user())->whereKey($employee->id)->exists(), 403);
        $request->validate(['confirmed' => 'required|accepted']);
        $faces->reset($request->user(), $employee);

        return back()->with('success', 'Data wajah direset. Pegawai akan diminta mendaftarkan wajah kembali saat membuka aplikasi.');
    }

    public function resetEmployeePassword(Request $request, Employee $employee, EmployeeSso $sso): RedirectResponse|JsonResponse
    {
        Access::manage($request->user());
        abort_unless(Access::scope(Employee::query(), $request->user())->whereKey($employee->id)->exists(), 403);
        $request->validate(['confirmed' => 'required|accepted']);
        $useSso = $sso->enabled();
        $temporaryPassword = null;
        if ($useSso) {
            if (! $request->expectsJson()) {
                throw ValidationException::withMessages(['operation' => 'Muat ulang halaman Data Pegawai untuk menggunakan reset SSO.']);
            }
            if (blank($employee->simpeg_id) || User::find($employee->user_id)?->role !== 'pegawai') {
                throw ValidationException::withMessages(['employee' => 'Pegawai belum memiliki akun mobile atau ID SIMPEG yang valid.']);
            }
            $temporaryPassword = $sso->resetPasswordByAdmin($employee->ssoEmployeeId());
        }

        DB::transaction(function () use ($request, $employee, $useSso): void {
            $employee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless(Access::scope(Employee::query(), $request->user())->whereKey($employee->id)->exists(), 403);
            $user = User::whereKey($employee->user_id)->lockForUpdate()->first();
            if (! $user || $user->role !== 'pegawai' || (! $useSso && blank($employee->nip))) {
                throw ValidationException::withMessages(['employee' => 'Pegawai belum memiliki akun mobile atau ID pegawai yang valid.']);
            }
            $user->forceFill($useSso
                ? ['remember_token' => null]
                : ['password' => $employee->nip, 'initial_password' => true, 'remember_token' => null])->save();
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('face_enrollment_challenges')->where('employee_id', $employee->id)->whereNull('used_at')
                ->update(['used_at' => now(), 'outcome' => 'PASSWORD_RESET', 'updated_at' => now()]);
            DB::table('attendance_challenges')->where('employee_id', $employee->id)->whereNull('used_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            Access::audit($request->user(), 'employee.password_reset', (string) $employee->id, $useSso ? ['provider' => 'sso'] : []);
        });

        $message = $useSso ? 'Password SSO berhasil direset. Pegawai perlu login kembali.' : 'Password direset menjadi ID pegawai. Pegawai perlu login kembali.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'temporary_password' => $temporaryPassword])->header('Cache-Control', 'private, no-store')
            : back()->with('success', $message);
    }

    public function faceEnrollment(Request $r, Employee $employee, FaceEnrollmentService $faces): JsonResponse
    {
        Access::manage($r->user());
        abort_unless(Access::scope(Employee::query(), $r->user())->whereKey($employee->id)->exists(), 403);

        return response()->json(['data' => $faces->adminData($employee)]);
    }

    public function rotateEmployeeFace(Request $r, Employee $employee, FaceEnrollmentService $faces): RedirectResponse
    {
        Access::manage($r->user());
        abort_unless(Access::scope(Employee::query(), $r->user())->whereKey($employee->id)->exists(), 403);
        $data = $r->validate(['degrees' => 'required|integer|in:90,180,270']);
        $faces->rotatePhoto($r->user(), $employee, (int) $data['degrees']);

        return back()->with('status', 'Orientasi foto wajah diperbarui.');
    }

    public function faceEnrollmentPhoto(Request $r, Employee $employee, FaceEnrollmentService $faces): HttpResponse
    {
        Access::manage($r->user());
        abort_unless(Access::scope(Employee::query(), $r->user())->whereKey($employee->id)->exists(), 403);

        $photo = $faces->registeredPhoto($employee);
        abort_if($photo === null, 404);

        return response($photo, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
