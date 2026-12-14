<?php

namespace App\Policies;

use App\Models\EmployeeRequest;
use App\Models\User;
use App\Services\Access;

class EmployeeRequestPolicy
{
    public function decide(User $user, EmployeeRequest $request): bool
    {
        if (! $user->active || (! Access::global($user) && ! in_array($request->office_id, Access::officeIds($user), true))) {
            return false;
        }

        if ($request->employee?->user_id === $user->id) {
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
