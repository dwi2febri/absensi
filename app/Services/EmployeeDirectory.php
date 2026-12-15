<?php

namespace App\Services;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EmployeeDirectory
{
    public const FILTER_RULES = [
        'branch_id' => 'nullable|integer',
        'office_id' => 'nullable|integer',
        'q' => 'nullable|string|max:100',
        'work_unit' => 'nullable|string|max:255',
        'position' => 'nullable|string|max:255',
        'job_level' => 'nullable|string|max:255',
        'job_group' => 'nullable|string|max:255',
        'employee_status' => 'nullable|in:active,inactive,all',
        'location_status' => 'nullable|in:available,missing',
        'face_status' => 'nullable|in:registered,missing',
    ];

    private function registeredEmployees(): QueryBuilder
    {
        return DB::table('face_enrollments')->select('employee_id')
            ->union(DB::table('face_registration_photos')->select('employee_id'));
    }

    private function filteredQuery(User $user, array $filters): Builder
    {
        $query = Access::scope(Employee::query(), $user);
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
            if ($faceStatus === 'registered') {
                $query->whereIn('id', $this->registeredEmployees());
            } else {
                $query->whereNotIn('id', $this->registeredEmployees());
            }
        }
        $locationStatus = $filters['location_status'] ?? null;
        if ($locationStatus) {
            $profiles = app(EmployeeLocationService::class)->profiles((clone $query)->get(['id', 'office_id']));
            $matchingIds = collect($profiles)
                ->filter(fn (array $profile): bool => ($profile['default_office']['allowed_count'] > 0) === ($locationStatus === 'available'))
                ->keys()->all();
            $query->whereIntegerInRaw('id', $matchingIds);
        }

        return $query->orderBy('name')->orderBy('id');
    }

    public function exportRows(User $user, array $filters): array
    {
        $employees = $this->filteredQuery($user, $filters)->get([
            'id', 'office_id', 'name', 'nip', 'simpeg_id', 'position', 'work_unit', 'job_level', 'job_group', 'phone', 'email', 'active',
        ]);
        $offices = Office::whereIn('id', $employees->pluck('office_id')->filter()->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $locations = app(EmployeeLocationService::class)->profiles($employees);

        return $employees->map(fn (Employee $employee): array => [
            $employee->name, $employee->nip, $employee->simpeg_id === null ? null : $employee->ssoEmployeeId(),
            $offices->get($employee->office_id)?->code, $offices->get($employee->office_id)?->name,
            $employee->position, $employee->work_unit, $employee->job_level, $employee->job_group,
            $employee->phone, $employee->email,
            $locations[$employee->id]['default_office']['allowed_count'], $employee->active ? 'Aktif' : 'Nonaktif',
        ])->all();
    }

    public function data(User $user, array $filters): array
    {
        $scope = Access::scope(Employee::query(), $user);
        $query = $this->filteredQuery($user, $filters);
        $canViewFace = Access::admin($user);
        $faceStatus = $filters['face_status'] ?? null;
        $locations = app(EmployeeLocationService::class);
        $options = [];
        foreach (['work_unit', 'position', 'job_level', 'job_group'] as $column) {
            $options[$column] = (clone $scope)->whereNotNull($column)->where($column, '!=', '')
                ->distinct()->orderBy($column)->pluck($column)->map(fn ($value) => ['value' => $value, 'label' => $value])->values();
        }
        $filteredEmployees = clone $query;
        $rows = $query->paginate((int) ($filters['per_page'] ?? 50))->withQueryString();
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
                default => (clone $filteredEmployees)->whereIn('id', $this->registeredEmployees())->count(),
            };
            $deviceCounts = EmployeeDevice::where('active', true)->whereIn('platform', ['android', 'web'])
                ->whereIn('employee_id', $filteredEmployees->reorder()->select('id'))
                ->selectRaw('platform, COUNT(*) AS total')->groupBy('platform')->pluck('total', 'platform');
        }

        return [
            'rows' => $rows,
            'exportUrl' => route('employees.export', Arr::only($filters, array_keys(self::FILTER_RULES)), absolute: false),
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
