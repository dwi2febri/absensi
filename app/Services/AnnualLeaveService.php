<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnualLeaveService
{
    public const DEFAULT_DAYS = 10;

    private function usage(array $employeeIds, int $year, string $status): Collection
    {
        return EmployeeRequest::whereIn('employee_id', $employeeIds)->where('type', 'cuti')->where('status', $status)
            ->whereBetween('start_date', [$year.'-01-01', $year.'-12-31'])
            ->selectRaw('employee_id, SUM(duration) AS total')->groupBy('employee_id')->pluck('total', 'employee_id');
    }

    public function initializeYear(int $year, ?array $employeeIds = null): int
    {
        if ($year < 2020 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Tahun harus antara 2020 dan 2100.']);
        }
        $created = 0;
        Employee::query()->when($employeeIds !== null, fn ($query) => $query->whereIn('id', $employeeIds))
            ->select('id')->chunkById(250, function ($employees) use ($year, &$created) {
                $created += DB::transaction(function () use ($employees, $year) {
                    $ids = $employees->pluck('id')->all();
                    Employee::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $used = $this->usage($ids, $year, 'approved');
                    $now = now();
                    $rows = array_map(fn ($id) => [
                        'employee_id' => $id, 'year' => $year, 'granted_days' => self::DEFAULT_DAYS,
                        'days' => max(0, self::DEFAULT_DAYS - (int) ($used[$id] ?? 0)),
                        'created_at' => $now, 'updated_at' => $now,
                    ], $ids);

                    return DB::table('leave_balances')->insertOrIgnore($rows);
                }, 3);
            });

        return $created;
    }

    public function summaries(array $employeeIds, int $year): array
    {
        if (! $employeeIds) {
            return [];
        }
        $balances = DB::table('leave_balances')->whereIn('employee_id', $employeeIds)->where('year', $year)->get()->keyBy('employee_id');
        $used = $this->usage($employeeIds, $year, 'approved');
        $pending = $this->usage($employeeIds, $year, 'submitted');
        $result = [];
        foreach ($employeeIds as $id) {
            $balance = $balances[$id] ?? null;
            $granted = (int) ($balance?->granted_days ?? self::DEFAULT_DAYS);
            $spent = (int) ($used[$id] ?? 0);
            $result[$id] = [
                'year' => $year, 'granted_days' => $granted, 'used_days' => $spent,
                'remaining_days' => (int) ($balance?->days ?? max(0, $granted - $spent)),
                'pending_days' => (int) ($pending[$id] ?? 0),
            ];
        }

        return $result;
    }

    public function lockedBalance(int $employeeId, int $year): object
    {
        Employee::where('id', $employeeId)->lockForUpdate()->firstOrFail();
        $this->initializeYear($year, [$employeeId]);

        return DB::table('leave_balances')->where('employee_id', $employeeId)->where('year', $year)->lockForUpdate()->firstOrFail();
    }

    public function setGrant(User $actor, Employee $employee, int $year, int $days): void
    {
        DB::transaction(function () use ($actor, $employee, $year, $days) {
            $balance = $this->lockedBalance($employee->id, $year);
            $used = (int) ($this->usage([$employee->id], $year, 'approved')[$employee->id] ?? 0);
            if ($days < $used) {
                throw ValidationException::withMessages(['days' => 'Jatah tidak boleh kurang dari '.$used.' hari cuti yang sudah digunakan.']);
            }
            DB::table('leave_balances')->where('id', $balance->id)->update(['granted_days' => $days, 'days' => $days - $used, 'updated_at' => now()]);
            Access::audit($actor, 'leave.balance', (string) $employee->id, ['year' => $year, 'before' => ['granted_days' => $balance->granted_days, 'remaining_days' => $balance->days], 'after' => ['granted_days' => $days, 'remaining_days' => $days - $used]]);
        }, 3);
    }
}
