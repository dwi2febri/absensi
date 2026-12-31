<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileProfile
{
    public function __construct(
        private EmployeePhotos $photos,
        private RequestService $requests,
        private FaceEnrollmentService $faces,
        private EmployeeSso $sso,
    ) {}

    public function forEmployee(Employee $employee, User $user): array
    {
        $version = $this->photos->version($employee);

        return [
            'data' => [...$employee->toArray(), 'photo_path' => $version === null ? null : "me/photo/{$employee->id}?v={$version}"],
            'office' => DB::table('offices')->find($employee->office_id),
            'approver' => $this->requests->approver($employee)?->only(['id', 'name']),
            'password_managed_by_sso' => $this->sso->enabled(),
            'initial_password' => ! $this->sso->enabled() && (bool) $user->initial_password,
            'onboarding' => $this->faces->status($employee),
            'profile_illustration_enabled' => (bool) app(ApplicationSettings::class)->values()['profile_illustration_enabled'],
            'server_time' => now()->toIso8601String(),
        ];
    }
}
