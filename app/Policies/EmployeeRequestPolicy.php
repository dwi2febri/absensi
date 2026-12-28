<?php

namespace App\Policies;

use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\Access;

class EmployeeRequestPolicy
{
    public function changeLeaveType(User $user, EmployeeRequest $request): bool
    {
        return $user->active && Access::admin($user)
            && (Access::global($user) || in_array($request->office_id, Access::officeIds($user), true))
            && $request->employee !== null && $request->employee->user_id !== $user->id;
    }

    public function decide(User $user, EmployeeRequest $request): bool
    {
        if (! $user->active || (! Access::global($user) && ! in_array($request->office_id, Access::officeIds($user), true))) {
            return false;
        }

        if ($request->employee?->user_id === $user->id) {
            return false;
        }

        if ($user->role === 'super_admin') {
            return true;
        }

        if (isset($request->details['approval_flow'])) {
            $flow = $request->details['approval_flow'];

            return $user->id === $request->approver_id || (
                $user->role === 'admin_sdm'
                && ($flow['steps'][$flow['stage']] ?? null) === 'Admin SDM'
            );
        }

        if ($user->role === 'admin') {
            return false;
        }

        return $user->id === $request->approver_id || (
            $user->role === 'admin_sdm'
            && ! in_array($request->type, ['klaim', 'lembur'], true)
            && $request->approver !== null
            && Access::admin($request->approver)
        );
    }
}
