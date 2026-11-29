<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\Access;

class EmployeeRequestPolicy
{
    public function decide(User $user, EmployeeRequest $request): bool
    {
        return $user->active && $user->id === $request->approver_id && Employee::where('id', $request->employee_id)->value('user_id') !== $user->id && (Access::global($user) || in_array($request->office_id, Access::officeIds($user)));
    }
}
