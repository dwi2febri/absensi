<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendanceRecordRequest;
use App\Http\Requests\EmployeeRequestSubmission;
use App\Models\Announcement;
use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\Branch;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Services\ActivityNotifications;
use App\Services\AnnualLeaveService;
use App\Services\ApiError;
use App\Services\ApplicationSettings;
use App\Services\AttendanceBreakdown;
use App\Services\AttendancePhotoStore;
use App\Services\AttendanceService;
use App\Services\EmployeeLocationService;
use App\Services\EmployeePhotos;
use App\Services\EmployeeSso;
use App\Services\FaceEnrollmentService;
use App\Services\FailedAccessAudit;
use App\Services\Idempotency;
use App\Services\MobileProfile;
use App\Services\PushDelivery;
use App\Services\RequestService;
use App\Services\WorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MobileController extends Controller
{
    private function employee(Request $r): Employee
    {
        $employee = $r->user()->employee;
        abort_unless($employee?->active, 403, 'Pegawai aktif diperlukan.');

        return $employee;
    }

    public function enrollment(Request $r, FaceEnrollmentService $faces): array
    {
        $employee = $this->employee($r);
        if ($r->isMethod('get')) {
            return ['data' => $faces->status($employee)];
        }
        $data = $r->validate(['employee_id' => 'prohibited', 'capture' => 'required|string|max:5000000', 'challenge_id' => 'required|uuid', 'device_id' => 'required|string|max:100', 'consent' => 'required|accepted']);

        return $faces->register($r->user(), $employee, $r->user()->currentAccessToken()->id, $data);
    }

    public function enrollmentChallenge(Request $r, FaceEnrollmentService $faces): array
    {
        $data = $r->validate(['device_id' => 'required|string|max:100', 'employee_id' => 'prohibited']);

        return $faces->challenge($this->employee($r), $r->user()->currentAccessToken()->id, $data['device_id']);
    }

    public function registrationChallenge(Request $r, FaceEnrollmentService $faces): array
    {
        $data = $r->validate(['device_id' => 'required|string|max:100', 'employee_id' => 'prohibited']);

        return $faces->challenge($this->employee($r), $r->user()->currentAccessToken()->id, $data['device_id'], photoRegistration: true);
    }

    public function registrationPhoto(Request $r, FaceEnrollmentService $faces): array
    {
        $data = $r->validate([
            'employee_id' => 'prohibited', 'device_id' => 'required|string|max:100',
            'challenge_id' => 'required|uuid', 'consent' => 'required|accepted',
            'current_password' => 'sometimes|required|string|max:128',
            'attachment' => 'required_without:capture|image|mimes:jpg,jpeg|extensions:jpg,jpeg|max:3072|dimensions:min_width=240,min_height=240,max_width=4096,max_height=4096',
            'capture' => 'sometimes|required|string|prohibits:attachment|max:4194304',
        ], [
            'attachment.required_without' => 'Foto wajah belum diterima server. Ambil ulang foto dan coba lagi.',
            'attachment.uploaded' => 'Server gagal menerima unggahan foto wajah. Ambil ulang foto dan coba lagi.',
        ]);

        if (isset($data['capture'])) {
            $bytes = base64_decode($data['capture'], strict: true);
            $size = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (! $size || $size[2] !== IMAGETYPE_JPEG || min($size[0], $size[1]) < 240 || max($size[0], $size[1]) > 4096) {
                ApiError::fail('FACE_PHOTO_INVALID', 'Foto wajah harus berupa JPEG dengan ukuran yang didukung. Ambil ulang foto melalui kamera.');
            }
        } else {
            $bytes = $r->file('attachment')->getContent();
        }
        unset($data['capture'], $data['attachment']);

        return $faces->registerPhoto($r->user(), $this->employee($r), $r->user()->currentAccessToken()->id, $data, $bytes);
    }

    public function leaveBalance(Request $r): array
    {
        $data = $r->validate(['year' => 'nullable|integer|between:2020,2100', 'by_type' => 'sometimes|boolean']);
        $employee = $this->employee($r);
        $year = (int) ($data['year'] ?? now('Asia/Jakarta')->format('Y'));
        $leave = app(AnnualLeaveService::class);
        $balances = $r->boolean('by_type') ? $leave->summariesByType([$employee->id], $year) : $leave->summaries([$employee->id], $year);

        return ['data' => $balances[$employee->id]];
    }

    public function me(Request $r, MobileProfile $profiles): array
    {
        return $profiles->forEmployee($this->employee($r), $r->user());
    }

    public function photo(Request $r, Employee $employee, EmployeePhotos $photos): StreamedResponse
    {
        abort_unless($this->employee($r)->is($employee), 404);

        return $photos->response($employee, $r->query('size') === 'avatar');
    }

    public function supportContacts(ApplicationSettings $settings): array
    {
        return ['data' => $settings->values()['support_contacts']];
    }

    public function updatePhoto(Request $r, EmployeePhotos $photos, MobileProfile $profiles): array
    {
        $employee = $this->employee($r);
        $r->validate([
            'employee_id' => 'prohibited',
            'attachment' => 'required|image|mimes:jpg,jpeg,png|max:5120|dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096',
        ], [
            'attachment.max' => 'Ukuran foto maksimal 5 MB.',
            'attachment.mimes' => 'Pilih foto berformat JPG atau PNG.',
            'attachment.dimensions' => 'Ukuran sisi foto harus antara 64 dan 4096 piksel.',
        ]);
        $photos->updateProfilePhoto($employee, $r->file('attachment'));

        return $profiles->forEmployee($employee, $r->user());
    }

    public function password(Request $r, EmployeeSso $sso): Response
    {
        $data = $r->validate(['current_password' => 'required|string|max:128', 'password' => 'required|string|min:12|max:128|confirmed']);
        if ($sso->enabled()) {
            $sso->changePassword($this->employee($r)->ssoEmployeeId(), $data['current_password'], $data['password']);
        } else {
            abort_unless(Hash::check($data['current_password'], $r->user()->password), 422, 'Kata sandi saat ini tidak sesuai.');
            $r->user()->forceFill(['password' => $data['password'], 'initial_password' => false])->save();
        }
        $r->user()->tokens()->where('id', '!=', $r->user()->currentAccessToken()->id)->delete();
        app(ActivityNotifications::class)->send($r->user()->id, 'security.password_changed', 'Kata sandi diperbarui', 'Kata sandi akun Anda berhasil diperbarui.');

        return response()->noContent();
    }

    public function requestOptions(Request $r): array
    {
        $employee = $this->employee($r);

        return [
            'approver' => app(RequestService::class)->approver($employee)?->only(['id', 'name']),
            'data' => Employee::where('office_id', $employee->office_id ?? -1)->where('active', true)->where('id', '!=', $employee->id)->orderBy('name')->get(['id', 'name', 'nip']),
            'leave_types' => DB::table('leave_types')->where('active', true)->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function payslips(Request $r): array
    {
        return ['data' => DB::table('payslips')->where('employee_id', $this->employee($r)->id)->whereNotNull('published_at')->orderByDesc('period')->get()->map(function ($row) {
            unset($row->pdf_path);
            $row->earnings = json_decode($row->earnings, true);
            $row->deductions = json_decode($row->deductions, true);

            return $row;
        })];
    }

    public function payslipDownload(Request $r, int $id): StreamedResponse
    {
        $row = DB::table('payslips')->where('id', $id)->where('employee_id', $this->employee($r)->id)->whereNotNull('published_at')->first();
        abort_unless($row?->pdf_path && Storage::disk('local')->exists($row->pdf_path), 404);

        return Storage::disk('local')->download($row->pdf_path, 'Slip-gaji-'.$row->period.'.pdf');
    }

    public function locations(Request $r): array
    {
        $profile = app(EmployeeLocationService::class)->forEmployee($this->employee($r));

        return ['data' => $profile['locations'], 'default_office' => $profile['default_office']];
    }

    public function schedule(Request $r, AttendanceService $attendance): array
    {
        $data = $r->validate(['from' => 'sometimes|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d|after_or_equal:from']);
        $from = $data['from'] ?? today('Asia/Jakarta')->toDateString();
        $to = $data['to'] ?? CarbonImmutable::parse($from)->addMonth()->toDateString();
        abort_if(CarbonImmutable::parse($from)->diffInDays($to, false) > 366 || $to < $from, 422, 'Rentang maksimal 366 hari.');

        $employee = $this->employee($r);

        return [
            'data' => app(WorkCalendarService::class)->range($employee, $from, $to),
            'active_overnight_shift' => $attendance->activeOvernightShift($employee),
        ];
    }

    public function devices(Request $r): array
    {
        $employee = $this->employee($r);
        if ($r->isMethod('get')) {
            return ['data' => EmployeeDevice::where('employee_id', $employee->id)->get()];
        }
        $data = $r->validate(['device_id' => 'required|string|max:100', 'name' => 'required|string|max:100', 'platform' => 'required|in:ios,android,web']);

        return ['data' => EmployeeDevice::register($employee, $data)];
    }

    public function revokeDevice(Request $r, EmployeeDevice $device): Response
    {
        abort_unless($device->employee_id === $this->employee($r)->id, 404);
        $wasActive = $device->active;
        $device->update(['active' => false]);
        if (app(PushDelivery::class)->enabled()) {
            DB::table('push_tokens')->where('user_id', $r->user()->id)->where('device_id', $device->device_id)->delete();
        }

        if ($wasActive) {
            app(ActivityNotifications::class)->send($r->user()->id, 'security.device_revoked', 'Akses perangkat dicabut', 'Akses salah satu perangkat pada akun Anda dicabut.', 'device', $device->id);
        }

        return response()->noContent();
    }

    public function challenge(Request $r): array
    {
        $data = $r->validate(['device_id' => 'required|string|max:100', 'action' => 'required|in:check-in,check-out']);
        $employee = $this->employee($r);
        app(FaceEnrollmentService::class)->requireEnrollment($employee);
        abort_unless(EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $data['device_id'])->where('active', true)->exists(), 403, 'Perangkat belum terdaftar.');
        $id = (string) Str::uuid();
        $nonce = Str::random(64);
        $issuedAt = now()->toImmutable();
        $expires = $issuedAt->addMinutes(2);
        DB::table('attendance_challenges')->insert(['id' => $id, 'employee_id' => $employee->id, 'device_id' => $data['device_id'], 'token_id' => $r->user()->currentAccessToken()->id, 'action' => $data['action'], 'nonce' => $nonce, 'expires_at' => $expires, 'created_at' => $issuedAt, 'updated_at' => $issuedAt]);

        return ['challenge_id' => $id, 'nonce' => $nonce, 'issued_at' => $issuedAt->toIso8601String(), 'expires_at' => $expires->toIso8601String()];
    }

    public function reportLocationFailure(Request $r): Response
    {
        $employee = $this->employee($r);
        $data = $r->validate([
            'action' => 'required|in:check-in,check-out',
            'code' => 'required|in:'.implode(',', FailedAccessAudit::DEVICE_CODES),
            'device_id' => 'required|string|max:100',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'accuracy_m' => 'nullable|numeric|min:0',
        ]);
        abort_unless(EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $data['device_id'])->where('active', true)->exists(), 403);
        FailedAccessAudit::attendance($r, $data['action'], $data['code'], deviceFailure: true);

        return response()->noContent();
    }

    public function attendance(AttendanceRecordRequest $r, string $action, AttendanceService $service, Idempotency $idempotency): array
    {
        $data = $r->validated();
        app(FaceEnrollmentService::class)->requireEnrollment($this->employee($r));
        try {
            return $idempotency->run($r, $action, fn () => $service->record($this->employee($r), $data, $action, $r->user()->currentAccessToken()->id));
        } catch (HttpResponseException $exception) {
            $code = $exception->getResponse()->getData(true)['error']['code'] ?? 'UNKNOWN';
            if (in_array($code, ['LIVENESS_FAILED', 'FACE_MISMATCH', 'FACE_PROVIDER_UNAVAILABLE', 'FACE_QUALITY_FAILED', 'FACE_REFERENCE_INVALID'])) {
                DB::table('attendance_challenges')->where('id', $data['challenge_id'])->where('employee_id', $this->employee($r)->id)->where('token_id', $r->user()->currentAccessToken()->id)->update(['used_at' => now()]);
                DB::table('face_verification_attempts')->insert(['employee_id' => $this->employee($r)->id, 'challenge_id' => $data['challenge_id'], 'outcome' => $code, 'created_at' => now(), 'updated_at' => now()]);
            }
            throw $exception;
        }
    }

    public function attendancePeriod(Request $r): array
    {
        $this->employee($r);
        $filters = $r->validate(['period_month' => 'nullable|date_format:Y-m']);

        return ['data' => AttendanceBreakdown::period($filters)];
    }

    public function history(Request $r, WorkCalendarService $calendar): LengthAwarePaginator
    {
        $data = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);

        $employee = $this->employee($r);
        $rows = AttendanceSession::where('employee_id', $employee->id)->when($data['from'] ?? null, fn ($q, $from) => $q->where('work_date', '>=', $from))->when($data['to'] ?? null, fn ($q, $to) => $q->where('work_date', '<=', $to))->orderByDesc('work_date')->paginate(31);
        if ($rows->isEmpty() || ! isset($data['from'], $data['to'])
            || CarbonImmutable::parse($data['from'])->addDays(30)->toDateString() < $data['to']) {
            return $rows;
        }

        $schedule = collect($calendar->ranges(collect([$employee]), $data['from'], $data['to'], useCurrentWeeklyFallback: true)->current())->keyBy('work_date');

        return $rows->through(function (AttendanceSession $session) use ($calendar, $schedule): AttendanceSession {
            $day = $schedule->get($session->work_date);
            if ($day !== null) {
                [$session->late_minutes, $session->early_minutes] = AttendanceService::timingMinutes(
                    $calendar->snapshot($day), $session->check_in_at, $session->check_out_at,
                );
            }

            return $session;
        });
    }

    public function employeeDirectory(Request $r, EmployeePhotos $photos): Paginator
    {
        $this->employee($r);
        $filters = $r->validate(['q' => 'nullable|string|max:100', 'branch_id' => 'nullable|integer', 'office_id' => 'nullable|integer|exists:offices,id', 'work_unit' => 'nullable|string|max:255', 'position' => 'nullable|string|max:255']);
        $query = Employee::where('employees.active', true)->leftJoin('offices', 'offices.id', '=', 'employees.office_id')
            ->select('employees.id', 'employees.name', 'employees.nip', 'employees.position', 'offices.name as office_name');
        if (! empty($filters['q'])) {
            $term = '%'.trim($filters['q']).'%';
            $query->where(fn ($match) => $match->whereLike('employees.name', $term)->orWhereLike('employees.nip', $term));
        }

        return $query->when($filters['branch_id'] ?? null, fn ($q, $branch) => $q->whereIn('employees.office_id', Office::query()
            ->when((int) $branch < 0, fn ($offices) => $offices->whereKey(abs((int) $branch))->whereIn('type', ['KP', 'KW']), fn ($offices) => $offices->where('branch_id', $branch))->select('id')))
            ->when($filters['work_unit'] ?? null, fn ($q, $unit) => $q->where('employees.work_unit', $unit))
            ->when($filters['office_id'] ?? null, fn ($q, $office) => $q->where('employees.office_id', $office))
            ->when($filters['position'] ?? null, fn ($q, $position) => $q->where('employees.position', $position))
            ->orderBy('employees.name')->orderBy('employees.id')->simplePaginate(25)
            ->through(fn (Employee $employee): array => [
                ...$employee->only(['id', 'name', 'nip', 'position', 'office_name']),
                'photo_path' => $photos->directoryAvatarPath($employee->id),
            ]);
    }

    public function employeeDirectoryAbsences(Request $r, EmployeePhotos $photos): array
    {
        $this->employee($r);
        $today = today('Asia/Jakarta')->toDateString();
        $types = DB::table('leave_types')->get(['id', 'name'])->keyBy('id')->all();
        $onLeave = EmployeeRequest::query()->where('status', 'approved')->whereIn('type', ['cuti', 'sakit'])
            ->where('start_date', '<=', $today)->where('end_date', '>=', $today)
            ->orderByDesc('id')->get(['employee_id', 'type', 'details', 'start_date', 'end_date'])
            ->map(fn (EmployeeRequest $request): EmployeeRequest => AttendanceBreakdown::reportingRequest($request, $types))->unique('employee_id')->keyBy('employee_id');

        return ['data' => Employee::query()->where('active', true)->whereIn('id', $onLeave->keys())
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'name' => $employee->name,
                'photo_path' => $photos->directoryAvatarPath($employee->id),
                'absence' => [
                    'type' => $onLeave[$employee->id]->type,
                    'label' => $types[(int) ($onLeave[$employee->id]->details['leave_type_id'] ?? 0)]->name
                        ?? $onLeave[$employee->id]->details['leave_type_name'] ?? ($onLeave[$employee->id]->type === 'sakit' ? 'Sakit' : 'Cuti'),
                    'start_date' => $onLeave[$employee->id]->start_date, 'end_date' => $onLeave[$employee->id]->end_date,
                ],
            ])];
    }

    public function employeeDirectoryDetail(Request $r, Employee $employee, EmployeePhotos $photos): array
    {
        $this->employee($r);
        abort_unless($employee->active, 404);

        return ['data' => [
            ...$employee->only(['id', 'name', 'nip', 'position', 'work_unit', 'job_level', 'email']),
            'office_name' => DB::table('offices')->where('id', $employee->office_id)->value('name'),
            'photo_path' => $photos->directoryAvatarPath($employee->id),
        ]];
    }

    public function employeeDirectoryFilters(Request $r): array
    {
        $this->employee($r);
        $staff = Employee::where('active', true);

        $offices = Office::where('active', true)->where('code', '!=', '000005')->orderBy('code')->get(['id', 'code', 'name', 'type', 'branch_id', 'active']);

        return ['offices' => $offices,
            'branches' => $offices->whereIn('type', ['KP', 'KW'])->map(fn (Office $office): array => ['id' => -$office->id, 'code' => $office->code, 'name' => $office->name])->values()
                ->concat(Branch::whereIn('id', $offices->pluck('branch_id')->filter())->where('code', '!=', '000005')->orderBy('code')->get(['id', 'code', 'name'])),
            'work_units' => (clone $staff)->whereNotNull('work_unit')->where('work_unit', '!=', '')->distinct()->orderBy('work_unit')->pluck('work_unit'),
            'positions' => $staff->whereNotNull('position')->where('position', '!=', '')->distinct()->orderBy('position')->pluck('position')];
    }

    public function employeeDirectoryPhoto(Request $r, Employee $employee, EmployeePhotos $photos): StreamedResponse
    {
        $this->employee($r);
        abort_unless($employee->active, 404);

        return $photos->response($employee, $r->query('size') === 'avatar');
    }

    public function attendanceSummary(Request $r, AttendanceService $attendance): JsonResponse
    {
        $period = $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        if (CarbonImmutable::parse($period['from'])->addDays(30)->toDateString() < $period['to']) {
            ApiError::fail('INVALID_PERIOD', 'Pilih periode paling lama 31 hari.');
        }

        $summary = $attendance->summary($this->employee($r), $period['from'], $period['to']);

        return response()->json($r->boolean('include_dates') ? $summary : ['data' => $summary['data']])
            ->header('Cache-Control', 'private, no-store');
    }

    public function transaction(Request $r, AttendanceEvent $event): array
    {
        abort_unless(AttendanceSession::where('id', $event->attendance_session_id)->where('employee_id', $this->employee($r)->id)->exists(), 404);

        return ['data' => $event];
    }

    public function attendanceEvidence(Request $r, AttendanceSession $session): Response
    {
        abort_unless($session->employee_id === $this->employee($r)->id, 404);
        $events = AttendanceEvent::where('attendance_session_id', $session->id)
            ->whereIn('action', ['check-in', 'check-out'])->orderBy('id')
            ->get(['id', 'action', 'server_time', 'latitude', 'longitude', 'accuracy_m', 'location_snapshot']);
        $photos = DB::table('attendance_event_photos')->whereNull('deleted_at')->whereIn('attendance_event_id', $events->modelKeys())->pluck('attendance_event_id')->flip();
        $effective = [
            'check-in' => $session->effectiveEvent($events, 'check-in')?->id,
            'check-out' => $session->effectiveEvent($events, 'check-out')?->id,
        ];

        return response(['data' => $events->map(fn (AttendanceEvent $event) => [
            ...$event->only(['id', 'action', 'server_time', 'latitude', 'longitude', 'accuracy_m']),
            'effective' => $event->id === $effective[$event->action],
            'location_name' => $event->location_snapshot['name'] ?? null,
            'photo_available' => $photos->has($event->id),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function attendancePhoto(Request $r, AttendanceEvent $event, AttendancePhotoStore $photos): Response
    {
        abort_unless(AttendanceSession::where('id', $event->attendance_session_id)->where('employee_id', $this->employee($r)->id)->exists(), 404);
        $photo = $photos->read($event->id);
        abort_if($photo === null, 404);

        return response($photo, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function requests(EmployeeRequestSubmission $r, RequestService $service, Idempotency $idempotency): array|LengthAwarePaginator
    {
        $employee = $this->employee($r);
        $claim = $r->is('api/v1/reimbursements');
        if ($r->isMethod('get')) {
            $filters = $r->validated();

            return EmployeeRequest::where('employee_id', $employee->id)
                ->addSelect(['rejection_reason' => DB::table('approval_actions')->select('note')
                    ->whereColumn('employee_request_id', 'employee_requests.id')
                    ->where('employee_requests.status', 'rejected')->where('decision', 'rejected')
                    ->orderByDesc('id')->limit(1)])
                ->when($claim, fn ($q) => $q->where('type', 'klaim'), fn ($q) => $q->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type)))
                ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
                ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('end_date', '>=', $from))
                ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('start_date', '<=', $to))
                ->orderByDesc('id')->paginate(20);
        }
        $data = $r->validated();
        $storedPaths = [];
        try {
            return $idempotency->run($r, 'request.create', function () use ($r, $employee, $data, $service, &$storedPaths) {
                $request = $service->submit($employee, $data);
                $storeFile = function ($file) use ($employee, &$storedPaths): string {
                    $path = $file->store('request-attachments/'.$employee->id, 'local');
                    if ($path === false) {
                        throw new \RuntimeException('Lampiran gagal disimpan.');
                    }
                    $storedPaths[] = $path;

                    return $path;
                };
                if ($file = $r->file('attachment')) {
                    $request->update(['attachment_path' => $storeFile($file), 'attachment_name' => $file->getClientOriginalName(), 'attachment_mime' => $file->getMimeType(), 'attachment_size' => $file->getSize()]);
                }
                if ($files = $r->file('attachments')) {
                    $request->update(['attachments' => array_map(fn ($file) => [
                        'path' => $storeFile($file), 'name' => $file->getClientOriginalName(), 'size' => $file->getSize(),
                    ], $files)]);
                }

                return ['data' => $request->toArray()];
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($storedPaths);
            throw $error;
        }
    }

    public function requestAttachment(Request $r, EmployeeRequest $request, ?int $index = null): StreamedResponse
    {
        abort_unless($request->employee_id === $this->employee($r)->id, 404);
        $file = $request->fileForDownload($index);
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->download($file['path'], $file['name']);
    }

    public function cancel(Request $r, EmployeeRequest $request): array
    {
        abort_unless($request->employee_id === $this->employee($r)->id, 404);
        DB::transaction(function () use ($request, $r): void {
            $changed = EmployeeRequest::where('id', $request->id)->where('status', 'submitted')->update(['status' => 'cancelled']);
            if (! $changed) {
                ApiError::fail('INVALID_TRANSITION', 'Hanya pengajuan menunggu yang dapat dibatalkan.', 409);
            }
            foreach (array_unique([$r->user()->id, $request->approver_id]) as $userId) {
                if ($userId) {
                    app(ActivityNotifications::class)->send($userId, 'request.cancelled', 'Pengajuan dibatalkan', 'Pengajuan #'.$request->id.' dibatalkan.', 'request', $request->id, 'request:'.$request->id.':cancelled');
                }
            }
        });

        return ['data' => $request->fresh()];
    }

    public function calendar(Request $r): array
    {
        return ['data' => DB::table('holidays')->orderBy('date')->get()];
    }

    public function calendarPeople(Request $r, EmployeePhotos $photos): array
    {
        $this->employee($r);
        $data = $r->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $data['month']);
        $leaves = EmployeeRequest::query()
            ->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
            ->where('employees.active', true)
            ->where('employee_requests.type', 'cuti')
            ->where('employee_requests.status', 'approved')
            ->where('employee_requests.start_date', '<=', $month->endOfMonth()->toDateString())
            ->where('employee_requests.end_date', '>=', $month->toDateString())
            ->orderBy('employees.name')->orderBy('employee_requests.id')
            ->toBase()->get(['employees.id', 'employees.name', 'employee_requests.start_date', 'employee_requests.end_date']);

        $staff = Employee::query()->where('active', true);
        $birthdays = (clone $staff)->whereBetween('birthday_month_day', [(int) $month->format('md'), (int) $month->endOfMonth()->format('md')])
            ->orderBy('name')->get(['id', 'name', 'birthday_month_day'])
            ->map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'name' => $employee->name,
                'date' => $month->setDay((int) $employee->birthday_month_day % 100)->toDateString(),
            ]);

        $photoPaths = [];
        $addPhoto = function (array $person) use ($photos, &$photoPaths): array {
            $id = (int) $person['id'];
            if (! array_key_exists($id, $photoPaths)) {
                $photoPaths[$id] = $photos->directoryAvatarPath($id);
            }

            return [...$person, 'photo_path' => $photoPaths[$id]];
        };

        return ['data' => [
            'leaves' => $leaves->map(fn (object $leave): array => $addPhoto((array) $leave)),
            'birthdays' => $birthdays->map($addPhoto),
            'birthdays_available' => $birthdays->isNotEmpty() || $staff->whereNotNull('birthday_month_day')->exists(),
        ]];
    }

    public function documents(Request $r): LengthAwarePaginator
    {
        $employee = $this->employee($r);
        $office = $employee->office_id;

        return Document::where(fn ($q) => $q->where('employee_id', $employee->id)->orWhere(fn ($q) => $q->whereNull('employee_id')->where(fn ($q) => $q->whereNull('office_id')->orWhere('office_id', $office))))->select('id', 'title', 'original_name', 'office_id', 'employee_id', 'created_at')->orderByDesc('id')->paginate(20);
    }

    public function download(Request $r, Document $document): StreamedResponse
    {
        $employee = $this->employee($r);
        abort_unless($document->employee_id ? $document->employee_id === $employee->id : ($document->office_id === null || $document->office_id === $employee->office_id), 404);

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    public function announcements(Request $r): LengthAwarePaginator
    {
        $office = $this->employee($r)->office_id;

        return Announcement::where(fn ($q) => $q->whereNull('office_id')->orWhere('office_id', $office))->orderByDesc('id')->paginate(20);
    }

    public function notifications(Request $r): LengthAwarePaginator
    {
        $employee = Employee::where('user_id', $r->user()->id)->where('active', true)->first(['id', 'office_id']);
        $notifications = DB::table('notifications')->where('user_id', $r->user()->id)
            ->where(function (Builder $query) use ($employee): void {
                $query->whereNull('subject_type')->orWhere('subject_type', '!=', 'announcement');
                if ($employee !== null) {
                    $query->orWhere(function (Builder $query) use ($employee): void {
                        $query->where('subject_type', 'announcement')->whereIn('subject_id',
                            Announcement::select('id')->where(fn ($query) => $query->whereNull('office_id')->orWhere('office_id', $employee->office_id))
                        );
                    });
                }
            })->orderByDesc('id')->paginate(20);
        $announcementIds = $notifications->getCollection()->where('subject_type', 'announcement')->pluck('subject_id')->filter()->unique();
        $announcements = collect();
        if ($announcementIds->isNotEmpty() && $employee !== null) {
            $announcements = Announcement::whereIn('id', $announcementIds)
                ->where(fn ($query) => $query->whereNull('office_id')->orWhere('office_id', $employee->office_id))
                ->get(['id', 'title', 'body'])->keyBy('id');
        }

        return $notifications->through(function (object $notification) use ($announcements): object {
            foreach (['created_at', 'updated_at', 'read_at', 'push_requested_at', 'push_prepared_at'] as $field) {
                if (isset($notification->{$field})) {
                    $notification->{$field} = CarbonImmutable::parse($notification->{$field}, 'UTC')->utc()->toIso8601String();
                }
            }

            if ($notification->subject_type === 'announcement') {
                $announcement = $announcements->get($notification->subject_id);
                $notification->title = $announcement?->title ?? 'Pengumuman tidak tersedia';
                $notification->body = $announcement?->body ?? 'Pengumuman telah dihapus atau tidak lagi berada dalam cakupan akses Anda.';
            }

            return $notification;
        });
    }

    public function readNotification(Request $r, int $id): Response
    {
        DB::table('notifications')->where('user_id', $r->user()->id)->where('id', $id)->update(['read_at' => now()]);

        return response()->noContent();
    }
}
