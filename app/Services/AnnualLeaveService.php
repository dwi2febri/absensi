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

    public const ANNUAL_TYPE_ID = 1;

    private function usage(array $employeeIds, int $year): Collection
    {
        return EmployeeRequest::whereIn('employee_id', $employeeIds)->where('type', 'cuti')->whereIn('status', ['approved', 'submitted'])
            ->whereBetween('start_date', [$year.'-01-01', $year.'-12-31'])
            ->get(['employee_id', 'details', 'duration', 'status'])
            ->groupBy(['employee_id', fn (EmployeeRequest $request) => $request->details['leave_type_id'] ?? self::ANNUAL_TYPE_ID, 'status'])
            ->map(fn (Collection $types) => $types->map(fn (Collection $statuses) => $statuses->map(fn (Collection $requests) => (int) $requests->sum('duration'))));
    }

    public function initializeYear(int $year, ?array $employeeIds = null): int
    {
        if ($year < 2020 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Tahun harus antara 2020 dan 2100.']);
        }
        $created = 0;
        $grant = (int) (DB::table('leave_types')->where('id', self::ANNUAL_TYPE_ID)->value('default_days') ?? self::DEFAULT_DAYS);
        Employee::query()->when($employeeIds !== null, fn ($query) => $query->whereIn('id', $employeeIds))
            ->select('id')->chunkById(250, function ($employees) use ($year, $grant, &$created) {
                $created += DB::transaction(function () use ($employees, $year, $grant) {
                    $ids = $employees->pluck('id')->all();
                    Employee::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                    $ids = array_values(array_diff($ids, DB::table('leave_balances')->whereIn('employee_id', $ids)
                        ->where('year', $year)->where('leave_type_id', self::ANNUAL_TYPE_ID)->pluck('employee_id')->all()));
                    if ($ids === []) {
                        return 0;
                    }
                    $usage = $this->usage($ids, $year);
                    $now = now();
                    $rows = array_map(fn ($id) => [
                        'employee_id' => $id, 'year' => $year, 'leave_type_id' => self::ANNUAL_TYPE_ID, 'granted_days' => $grant,
                        'days' => max(0, $grant - ($usage[$id][self::ANNUAL_TYPE_ID]['approved'] ?? 0)),
                        'created_at' => $now, 'updated_at' => $now,
                    ], $ids);

                    return DB::table('leave_balances')->insertOrIgnore($rows);
                }, 3);
            });

        return $created;
    }

    public function summaries(array $employeeIds, int $year): array
    {
        return array_map(fn (array $types) => $types[self::ANNUAL_TYPE_ID], $this->summarizeTypes($employeeIds, $year, self::ANNUAL_TYPE_ID));
    }

    public function summariesByType(array $employeeIds, int $year): array
    {
        return array_map('array_values', $this->summarizeTypes($employeeIds, $year));
    }

    private function summarizeTypes(array $employeeIds, int $year, ?int $typeId = null): array
    {
        if (! $employeeIds) {
            return [];
        }
        $types = DB::table('leave_types')->when($typeId !== null, fn ($query) => $query->where('id', $typeId))->orderByDesc('active')->orderBy('name')->get();
        $balances = DB::table('leave_balances')->whereIn('employee_id', $employeeIds)->where('year', $year)
            ->when($typeId !== null, fn ($query) => $query->where('leave_type_id', $typeId))
            ->get()->groupBy('employee_id')->map(fn (Collection $rows) => $rows->keyBy('leave_type_id'));
        $usage = $this->usage($employeeIds, $year);
        $result = [];
        foreach ($employeeIds as $id) {
            foreach ($types as $type) {
                $balance = $balances[$id][$type->id] ?? null;
                $spent = $usage[$id][$type->id]['approved'] ?? 0;
                $grant = (int) ($balance?->grant_overridden ? $balance->granted_days : $type->default_days);
                $summary = [
                    'year' => $year, 'granted_days' => $grant, 'used_days' => $spent,
                    'remaining_days' => $this->remaining($balance, $grant, $spent),
                    'pending_days' => $usage[$id][$type->id]['submitted'] ?? 0,
                    ...($type->unlimited ? ['unlimited' => true] : []),
                ];
                $result[$id][$type->id] = $typeId === null
                    ? ['leave_type_id' => (int) $type->id, 'name' => $type->name, 'active' => (bool) $type->active, ...$summary]
                    : $summary;
            }
        }

        return $result;
    }

    private function remaining(?object $balance, int $grant, int $spent): int
    {
        return $balance !== null && (int) $balance->granted_days === $grant
            ? (int) $balance->days
            : max(0, $grant - $spent);
    }

    public function lockedBalance(int $employeeId, int $year, int $typeId = self::ANNUAL_TYPE_ID): object
    {
        Employee::where('id', $employeeId)->lockForUpdate()->firstOrFail();
        $type = DB::table('leave_types')->where('id', $typeId)->sharedLock()->firstOrFail();
        $key = ['employee_id' => $employeeId, 'year' => $year, 'leave_type_id' => $typeId];
        $query = DB::table('leave_balances')->where($key);
        $balance = $query->lockForUpdate()->first();
        $grant = (int) ($balance?->grant_overridden ? $balance->granted_days : $type->default_days);
        if ($balance === null || (int) $balance->granted_days !== $grant) {
            $spent = $this->usage([$employeeId], $year)[$employeeId][$typeId]['approved'] ?? 0;
            $values = ['granted_days' => $grant, 'days' => max(0, $grant - $spent), 'updated_at' => now()];
            if ($balance !== null) {
                $query->update($values);
                $id = $balance->id;
            } else {
                $id = DB::table('leave_balances')->insertGetId([...$key, ...$values, 'created_at' => now()]);
            }

            return (object) ['id' => $id, 'unlimited' => (bool) $type->unlimited, ...$values];
        }

        $balance->unlimited = (bool) $type->unlimited;

        return $balance;
    }

    public function setGrant(User $actor, Employee $employee, int $year, int $days, int $typeId = self::ANNUAL_TYPE_ID): void
    {
        DB::transaction(function () use ($actor, $employee, $year, $days, $typeId) {
            $balance = $this->lockedBalance($employee->id, $year, $typeId);
            if ($balance->unlimited) {
                throw ValidationException::withMessages(['days' => 'Jenis cuti ini tidak memiliki batas kuota.']);
            }
            $used = $this->usage([$employee->id], $year)[$employee->id][$typeId]['approved'] ?? 0;
            if ($days < $used) {
                throw ValidationException::withMessages(['days' => 'Jatah tidak boleh kurang dari '.$used.' hari cuti yang sudah digunakan.']);
            }
            DB::table('leave_balances')->where('id', $balance->id)->update(['granted_days' => $days, 'days' => $days - $used, 'grant_overridden' => true, 'updated_at' => now()]);
            if ($employee->user_id && (int) $balance->granted_days !== $days) {
                app(ActivityNotifications::class)->send($employee->user_id, 'leave.balance_changed', 'Saldo cuti diperbarui', 'Admin memperbarui jatah cuti Anda. Buka SEMAR untuk melihat detail.');
            }
            Access::audit($actor, 'leave.balance', (string) $employee->id, ['year' => $year, 'leave_type_id' => $typeId, 'before' => ['granted_days' => $balance->granted_days, 'remaining_days' => $balance->days], 'after' => ['granted_days' => $days, 'remaining_days' => $days - $used]]);
        }, 3);
    }
}
