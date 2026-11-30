<?php

namespace App\Services;

use App\Models\AttendanceLocation;
use App\Models\Employee;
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
        if ($faceStatus && Access::admin($user)) {
            $query->where(function ($query) use ($faceStatus) {
                $enrollments = DB::table('face_enrollments')->select('employee_id');
                $photos = DB::table('face_registration_photos')->select('employee_id');
                if ($faceStatus === 'registered') {
                    $query->whereIn('id', $enrollments)->orWhereIn('id', $photos);
                } else {
                    $query->whereNotIn('id', $enrollments)->whereNotIn('id', $photos);
                }
            });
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

        return [
            'rows' => $rows,
            'locationAccess' => collect($locations->profiles($rows->getCollection()))->map(function (array $profile): array {
                $access = $profile['default_office'];

                return [...$access, 'status' => $access['allowed_count'] > 0 ? 'ready' : $access['status'],
                    'default_locations' => collect($profile['locations'])->where('source', 'office_default')
                        ->map(fn (array $entry): array => ['id' => $entry['location']->id, 'name' => $entry['location']->name])->values()->all()];
            }),
            'mapConfig' => ['apiKey' => config('hadir.google_maps_browser_key'), 'mapId' => config('hadir.google_maps_map_id')],
            'locations' => AttendanceLocation::whereIn('office_id', $officeIds)->get(),
            'assignments' => LocationAssignment::whereIn('employee_id', $pageIds)->get(),
            'history' => DB::table('employee_assignments')->whereIn('employee_id', $pageIds)->orderByDesc('id')->get(),
            'filterOptions' => $options,
            'lastSyncedAt' => $lastSyncedAt ? CarbonImmutable::parse($lastSyncedAt, 'UTC')->toIso8601String() : null,
            'activeCount' => (clone $scope)->where('active', true)->count(),
            'canSync' => Access::global($user),
            'leaveYear' => $leaveYear,
            'leaveYears' => array_reverse(range(2020, 2100)),
            'leaveBalances' => app(AnnualLeaveService::class)->summaries($pageIds->all(), $leaveYear),
        ];
    }
}
