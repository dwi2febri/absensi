<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmployeeAccountService
{
    public function provision(Employee $employee): bool
    {
        return DB::transaction(function () use ($employee): bool {
            $employee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if (! $employee->active || $employee->user_id || ! $employee->nip) {
                return false;
            }
            $email = 'pegawai.'.Str::lower(bin2hex($employee->nip)).'@siabsen.local';
            $user = User::create(['name' => $employee->name, 'email' => $email, 'password' => $employee->nip, 'role' => 'pegawai', 'active' => true, 'all_offices' => false]);
            $user->forceFill(['initial_password' => true])->save();
            $employee->update(['user_id' => $user->id]);
            Access::audit($user, 'employee.account.initialize', (string) $employee->id, ['credential' => 'employee_id']);

            return true;
        });
    }
}
