<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RequestService
{
    public function approver(Employee $employee, string $type = 'cuti'): ?User
    {
        if (! $employee->office_id) {
            return null;
        }

        return app(AdminAccessSettings::class)->approver($employee, $type);
    }

    public function submit(Employee $employee, array $data): EmployeeRequest
    {
        if (! $employee->office_id) {
            ApiError::fail('OFFICE_REQUIRED', 'Pegawai belum memiliki penempatan.');
        }
        $officeId = $employee->office_id;
        $settings = app(AdminAccessSettings::class);
        $flow = $settings->approvalFlow($employee);
        $flowApprovers = $flow === null ? [] : $settings->flowApprovers($employee, $flow);
        $approver = $flow === null ? $this->approver($employee, $data['type']) : ($flowApprovers[0] ?? null);
        if (! $approver) {
            ApiError::fail('APPROVER_NOT_CONFIGURED', 'Approver belum dikonfigurasi.');
        }
        unset($data['details']['duration_minutes'], $data['details']['approval_flow']);
        $duration = 0;
        if ($data['type'] === 'koreksi' && $data['start_date'] !== $data['end_date']) {
            ApiError::fail('CORRECTION_DATE_REQUIRED', 'Pengajuan absensi hanya dapat diajukan untuk satu tanggal presensi.');
        }
        if ($data['type'] === 'cuti') {
            if (substr($data['start_date'], 0, 4) !== substr($data['end_date'], 0, 4)) {
                ApiError::fail('LEAVE_YEAR_BOUNDARY', 'Pisahkan pengajuan cuti per tahun.');
            }
            $duration = count(app(WorkCalendarService::class)->range($employee, $data['start_date'], $data['end_date'], includeFlexible: false));
            if (! $duration) {
                ApiError::fail('NO_WORK_DAYS', 'Tidak ada jadwal kerja pada periode cuti.');
            }
        } elseif ($data['type'] === 'izin' && ($data['details']['duration_mode'] ?? null) === 'hours') {
            if ($data['start_date'] !== $data['end_date']) {
                ApiError::fail('INVALID_HOURLY_PERIOD', 'Izin beberapa jam harus pada tanggal yang sama.');
            }
            $from = CarbonImmutable::parse($data['start_date'].' '.$data['details']['start_time'], 'Asia/Jakarta');
            $to = CarbonImmutable::parse($data['end_date'].' '.$data['details']['end_time'], 'Asia/Jakarta');
            $minutes = (int) $from->diffInMinutes($to, false);
            if ($minutes < 1) {
                ApiError::fail('INVALID_HOURLY_PERIOD', 'Jam selesai harus setelah jam mulai.');
            }
            $data['details']['duration_minutes'] = $minutes;
            $duration = 1;
        } elseif ($data['type'] === 'lembur') {
            $duration = $data['duration'] ?? 0;
            if (! $duration) {
                ApiError::fail('DURATION_REQUIRED', 'Durasi lembur dalam menit diperlukan.');
            }
        } else {
            $duration = iterator_count(CarbonPeriod::create($data['start_date'], $data['end_date']));
        }
        if ($data['type'] === 'klaim' && empty($data['amount'])) {
            ApiError::fail('AMOUNT_REQUIRED', 'Nominal klaim diperlukan.');
        }
        if (! empty($data['details']['replacement_employee_id'])) {
            abort_unless(Employee::where('id', $data['details']['replacement_employee_id'])->where('office_id', $officeId)->where('active', true)->where('id', '!=', $employee->id)->exists(), 422, 'Pengganti tugas harus pegawai aktif di kantor yang sama.');
        }

        return DB::transaction(function () use ($employee, $data, $duration, $approver, $officeId, $flow, $flowApprovers) {
            DB::table('employees')->where('id', $employee->id)->lockForUpdate()->first();
            if ($data['type'] === 'koreksi') {
                if (EmployeeRequest::where('employee_id', $employee->id)->where('type', 'koreksi')->where('status', 'submitted')->where('start_date', $data['start_date'])->exists()) {
                    ApiError::fail('CORRECTION_PENDING', 'Sudah ada pengajuan absensi yang menunggu untuk tanggal ini.', 409);
                }
                $data['details'] = app(AttendanceCorrection::class)->prepare($employee, $data['start_date'], $data['details'] ?? []);
            }
            unset($data['details']['leave_type_name']);
            if ($data['type'] === 'cuti') {
                $leaveType = DB::table('leave_types')->where('id', $data['details']['leave_type_id'] ?? 1)
                    ->where('active', true)->lockForUpdate()->first();
                if (! $leaveType) {
                    ApiError::fail('LEAVE_TYPE_UNAVAILABLE', 'Jenis cuti tidak tersedia. Pilih jenis cuti yang aktif.');
                }
                $data['details']['leave_type_id'] = $leaveType->id;
                $data['details']['leave_type_name'] = $leaveType->name;
            } else {
                unset($data['details']['leave_type_id']);
            }
            if (in_array($data['type'], ['cuti', 'sakit', 'izin'])) {
                $overlap = EmployeeRequest::where('employee_id', $employee->id)->whereIn('type', ['cuti', 'sakit', 'izin'])->whereIn('status', ['submitted', 'approved'])->where('start_date', '<=', $data['end_date'])->where('end_date', '>=', $data['start_date'])->exists();
                if ($overlap) {
                    ApiError::fail('REQUEST_OVERLAP', 'Periode bertumpang tindih dengan pengajuan aktif.', 409);
                }
            }
            if ($flow !== null) {
                $data['details']['approval_flow'] = ['id' => $flow['id'], 'name' => $flow['name'], 'steps' => $flow['steps'], 'approver_ids' => array_map(fn (User $user) => $user->id, $flowApprovers), 'stage' => 0];
            }
            $request = EmployeeRequest::create(['employee_id' => $employee->id, 'office_id' => $officeId, 'approver_id' => $approver->id, 'type' => $data['type'], 'status' => 'submitted', 'start_date' => $data['start_date'], 'end_date' => $data['end_date'], 'reason' => $data['reason'], 'duration' => $duration, 'amount' => $data['amount'] ?? null, 'details' => $data['details'] ?? []]);
            app(ActivityNotifications::class)->send($approver->id, 'request.submitted', 'Pengajuan baru', $employee->name.' mengajukan '.$data['type'].'.', 'request', $request->id, 'request:'.$request->id.':submitted');

            return $request;
        });
    }

    /**
     * @param  Collection<int, EmployeeRequest>  $pending
     * @return list<int>
     */
    public function bulkApprovalCandidates(User $actor, Collection $pending): array
    {
        $allowed = $pending->filter(fn (EmployeeRequest $item) => $item->employee && $actor->can('decide', $item));
        $balances = [];
        $leaveService = app(AnnualLeaveService::class);
        foreach ($allowed->where('type', 'cuti')->groupBy(fn (EmployeeRequest $item) => substr($item->start_date, 0, 4)) as $year => $requests) {
            $balances[$year] = $leaveService->summariesByType($requests->pluck('employee_id')->unique()->all(), (int) $year);
        }

        $ids = [];
        $reserved = [];
        $corrections = app(AttendanceCorrection::class);
        foreach ($allowed as $item) {
            if ($this->nextApproverId($item) !== null) {
                $ids[] = $item->id;

                continue;
            }
            if ($item->type === 'koreksi') {
                if (isset($item->details['adjust_recorded_clock'])) {
                    continue;
                }
                try {
                    $corrections->checkApproval($item);
                } catch (ValidationException|HttpResponseException|ModelNotFoundException) {
                    continue;
                }
            }
            if ($item->type === 'cuti') {
                $year = substr($item->start_date, 0, 4);
                $type = (int) ($item->details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID);
                $balance = collect($balances[$year][$item->employee_id] ?? [])->firstWhere('leave_type_id', $type);
                $key = $item->employee_id.':'.$year.':'.$type;
                $used = $reserved[$key] ?? 0;
                if (empty($balance['unlimited']) && $used + $item->duration > ($balance['remaining_days'] ?? 0)) {
                    continue;
                }
                $reserved[$key] = $used + $item->duration;
            }
            $ids[] = $item->id;
        }

        return $ids;
    }

    public function changeLeaveType(User $actor, EmployeeRequest $request, int $leaveTypeId): void
    {
        DB::transaction(function () use ($actor, $request, $leaveTypeId): void {
            $request = EmployeeRequest::lockForUpdate()->findOrFail($request->id);
            Gate::forUser($actor)->authorize('changeLeaveType', $request);
            if ($request->type !== 'cuti' || $request->status !== 'submitted') {
                throw ValidationException::withMessages(['leave_type_id' => 'Jenis cuti hanya bisa diubah selama pengajuan cuti masih menunggu.']);
            }
            $leaveType = DB::table('leave_types')->where('id', $leaveTypeId)->where('active', true)->sharedLock()->first();
            if ($leaveType === null) {
                throw ValidationException::withMessages(['leave_type_id' => 'Pilih jenis cuti yang aktif.']);
            }
            $details = $request->details ?? [];
            $before = (int) ($details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID);
            if ($before === $leaveTypeId) {
                return;
            }
            $request->update(['details' => [...$details, 'leave_type_id' => $leaveTypeId, 'leave_type_name' => $leaveType->name]]);
            if ($request->employee->user_id) {
                app(ActivityNotifications::class)->send($request->employee->user_id, 'request.leave_type_changed', 'Jenis cuti diperbarui', 'Jenis cuti pada pengajuan #'.$request->id.' diperbarui.', 'request', $request->id);
            }
            Access::audit($actor, 'request.leave_type_changed', (string) $request->id, ['from_leave_type_id' => $before, 'to_leave_type_id' => $leaveTypeId]);
        }, 3);
    }

    public function decide(User $actor, EmployeeRequest $request, string $decision, ?string $note): EmployeeRequest
    {
        return DB::transaction(function () use ($actor, $request, $decision, $note) {
            $request = EmployeeRequest::lockForUpdate()->findOrFail($request->id);
            Gate::forUser($actor)->authorize('decide', $request);
            if ($request->status !== 'submitted') {
                ApiError::fail('REQUEST_ALREADY_DECIDED', 'Pengajuan sudah diputuskan atau dibatalkan.', 409);
            }
            $nextApproverId = $this->nextApproverId($request);
            if ($decision === 'approved' && $nextApproverId !== null) {
                $next = User::whereKey($nextApproverId)->where('active', true)->first();
                if ($next === null || $next->id === $request->employee->user_id || (! Access::global($next) && ! in_array($request->office_id, Access::officeIds($next), true))) {
                    ApiError::fail('APPROVER_NOT_CONFIGURED', 'Approver tahap berikutnya tidak tersedia. Hubungi Super Admin.');
                }
                $details = $request->details;
                $stage = $details['approval_flow']['stage'];
                $details['approval_flow']['stage']++;
                $request->update(['approver_id' => $next->id, 'details' => $details]);
                DB::table('approval_actions')->insert(['employee_request_id' => $request->id, 'user_id' => $actor->id, 'decision' => $decision, 'note' => 'Tahap '.($stage + 1).' disetujui.'.($note ? ' '.$note : ''), 'created_at' => now(), 'updated_at' => now()]);
                app(ActivityNotifications::class)->send($next->id, 'request.next_approval', 'Persetujuan tahap berikutnya', 'Pengajuan #'.$request->id.' menunggu persetujuan Anda.', 'request', $request->id, 'request:'.$request->id.':stage:'.$details['approval_flow']['stage']);
                Access::audit($actor, 'request.stage_approved', (string) $request->id, ['stage' => $stage, 'next_approver_id' => $next->id, 'note' => $note]);

                return $request;
            }
            if ($decision === 'approved' && $request->type === 'cuti') {
                $balance = app(AnnualLeaveService::class)->lockedBalance(
                    $request->employee_id,
                    (int) substr($request->start_date, 0, 4),
                    (int) ($request->details['leave_type_id'] ?? AnnualLeaveService::ANNUAL_TYPE_ID),
                );
                if (! $balance->unlimited && $balance->days < $request->duration) {
                    ApiError::fail('LEAVE_BALANCE_INSUFFICIENT', 'Saldo cuti tidak mencukupi.');
                }
                DB::table('leave_balances')->where('id', $balance->id)->update([
                    'days' => max(0, $balance->days - $request->duration),
                    'updated_at' => now(),
                ]);
                DB::table('leave_ledger')->insert(['leave_balance_id' => $balance->id, 'employee_request_id' => $request->id, 'change' => -$request->duration, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($decision === 'approved' && $request->type === 'koreksi') {
                app(AttendanceCorrection::class)->approve($actor, $request);
            }
            $request->update(['status' => $decision]);
            DB::table('approval_actions')->insert(['employee_request_id' => $request->id, 'user_id' => $actor->id, 'decision' => $decision, 'note' => $note, 'created_at' => now(), 'updated_at' => now()]);
            $userId = Employee::find($request->employee_id)->user_id;
            if ($userId) {
                app(ActivityNotifications::class)->send($userId, 'request.'.$decision, 'Keputusan pengajuan', 'Pengajuan #'.$request->id.' '.$decision.'.', 'request', $request->id, 'request:'.$request->id.':'.$decision);
            }
            Access::audit($actor, 'request.'.$decision, (string) $request->id, ['note' => $note]);

            return $request;
        }, 3);
    }

    private function nextApproverId(EmployeeRequest $request): ?int
    {
        $flow = $request->details['approval_flow'] ?? null;

        return $flow['approver_ids'][($flow['stage'] ?? 0) + 1] ?? null;
    }
}
