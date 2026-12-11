<?php

namespace App\Services;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class EmployeeDirectory
{
    public function data(User $user, array $filters): array
    {
        $scope = Access::scope(Employee::query(), $user);
        $query = clone $scope;
        $canViewFace = Access::admin($user);
        $registeredEmployees = DB::table('face_enrollments')->select('employee_id')
            ->union(DB::table('face_registration_photos')->select('employee_id'));
        if (! empty($filters['branch_id'])) {
            $query->whereIn('office_id', app(ReportService::class)->offices($user, $filters));
        }
        if (! empty($filters['office_id'])) {
            $query->where('office_id', $filters['office_id']);
        }
        if (! empty($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($query) use ($term) {
                $query->where('name', 'like', $term)->orWhere('nip', 'like', $term)->orWhere('simpeg_id', 'like', $term)
                    ->orWhere('position', 'like', $term)->orWhere('work_unit', 'like', $term)
                    ->orWhere('job_level', 'like', $term)->orWhere('job_group', 'like', $term)
                    ->orWhereIn('office_id', Office::where('name', 'like', $term)->orWhere('code', 'like', $term)->select('id'));
            });
        }
        foreach (['work_unit', 'position', 'job_level', 'job_group'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        $state = $filters['employee_status'] ?? 'active';
        if (in_array($state, ['active', 'inactive'], true)) {
            $query->where('active', $state === 'active');
        }
        $faceStatus = $filters['face_status'] ?? null;
        if ($faceStatus && $canViewFace) {
            if ($faceStatus === 'registered') {
                $query->whereIn('id', $registeredEmployees);
            } else {
                $query->whereNotIn('id', $registeredEmployees);
            }
        }
        $locations = app(EmployeeLocationService::class);
        $locationStatus = $filters['location_status'] ?? null;
        if ($locationStatus) {
            $profiles = $locations->profiles((clone $query)->get(['id', 'office_id']));
            $matchingIds = collect($profiles)
                ->filter(fn (array $profile): bool => ($profile['default_office']['allowed_count'] > 0) === ($locationStatus === 'available'))
                ->keys()->all();
            $query->whereIntegerInRaw('id', $matchingIds);
        }
        $options = [];
        foreach (['work_unit', 'position', 'job_level', 'job_group'] as $column) {
            $options[$column] = (clone $scope)->whereNotNull($column)->where($column, '!=', '')
                ->distinct()->orderBy($column)->pluck($column)->map(fn ($value) => ['value' => $value, 'label' => $value])->values();
        }
        $filteredEmployees = clone $query;
        $rows = $query->orderBy('name')->orderBy('id')->paginate((int) ($filters['per_page'] ?? 50))->withQueryString();
        $photos = app(EmployeePhotos::class);
        $rows->getCollection()->each(function (Employee $employee) use ($photos): void {
            $version = $photos->version($employee);
            $employee->setAttribute('photo_url', $version === null ? null : route('employees.photo', ['employee' => $employee, 'v' => $version], absolute: false));
        });
        $pageIds = $rows->getCollection()->pluck('id');
        $officeIds = Access::scope(Office::query(), $user, 'id')->pluck('id');
        $lastSyncedAt = (clone $scope)->max('synced_at');
        $leaveYear = (int) ($filters['leave_year'] ?? now('Asia/Jakarta')->format('Y'));
        $registeredCount = null;
        $deviceCounts = null;
        if ($canViewFace) {
            $registeredCount = match ($faceStatus) {
                'registered' => $rows->total(),
                'missing' => 0,
                default => (clone $filteredEmployees)->whereIn('id', $registeredEmployees)->count(),
            };
            $deviceCounts = EmployeeDevice::where('active', true)->whereIn('platform', ['android', 'web'])
                ->whereIn('employee_id', $filteredEmployees->select('id'))
                ->selectRaw('platform, COUNT(*) AS total')->groupBy('platform')->pluck('total', 'platform');
        }

        return [
            'rows' => $rows,
            'locationAccess' => collect($locations->profiles($rows->getCollection()))->map(function (array $profile): array {
                $access = $profile['default_office'];

                return [...$access, 'status' => $access['allowed_count'] > 0 ? 'ready' : $access['status'],
                    'default_locations' => $profile['office_locations']];
            }),
            'mapConfig' => ['apiKey' => config('hadir.google_maps_browser_key'), 'mapId' => config('hadir.google_maps_map_id')],
            'locations' => AttendanceLocation::whereIn('office_id', $officeIds)->get(),
            'assignments' => LocationAssignment::whereIn('employee_id', $pageIds)->get(),
            'history' => DB::table('employee_assignments')->whereIn('employee_id', $pageIds)->orderByDesc('id')->get(),
            'filterOptions' => $options,
            'lastSyncedAt' => $lastSyncedAt ? CarbonImmutable::parse($lastSyncedAt, 'UTC')->toIso8601String() : null,
            'activeCount' => (clone $scope)->where('active', true)->count(),
            'faceRegistrationCounts' => $registeredCount === null ? null : [
                'registered' => $registeredCount,
                'missing' => max(0, $rows->total() - $registeredCount),
            ],
            'deviceCounts' => $deviceCounts === null ? null : [
                'apk' => (int) ($deviceCounts['android'] ?? 0),
                'pwa' => (int) ($deviceCounts['web'] ?? 0),
            ],
            'canSync' => Access::global($user),
            'ssoPasswordReset' => app(EmployeeSso::class)->enabled(),
            'simpegSync' => app(SimpegService::class)->status(),
            'leaveYear' => $leaveYear,
            'leaveYears' => array_reverse(range(2020, 2100)),
            'leaveBalances' => app(AnnualLeaveService::class)->summaries($pageIds->all(), $leaveYear),
        ];
    }
}
