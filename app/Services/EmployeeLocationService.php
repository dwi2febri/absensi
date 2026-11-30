<?php

namespace App\Services;

use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\LocationAssignment;
use App\Models\Office;
use Illuminate\Support\Collection;

class EmployeeLocationService
{
    public function forEmployee(Employee $employee): array
    {
        return $this->profiles(collect([$employee]))[$employee->id];
    }

    public function profiles(Collection $employees): array
    {
        if ($employees->isEmpty()) {
            return [];
        }
        $today = today('Asia/Jakarta')->toDateString();
        $assignments = LocationAssignment::whereIn('employee_id', $employees->pluck('id'))
            ->where('valid_from', '<=', $today)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $today))
            ->orderByDesc('id')->get();
        $locations = AttendanceLocation::where(fn ($query) => $query->whereIn('office_id', $employees->pluck('office_id')->filter())
            ->orWhereIn('id', $assignments->pluck('attendance_location_id')))->get()->keyBy('id');
        $offices = Office::whereIn('id', $employees->pluck('office_id')->merge($locations->pluck('office_id'))->filter()->unique())->get()->keyBy('id');
        $byOffice = $locations->where('assignment_only', false)->groupBy('office_id');
        $byEmployee = $assignments->groupBy('employee_id');
        $result = [];
        foreach ($employees as $employee) {
            $office = $offices->get($employee->office_id);
            $own = $byOffice->get($employee->office_id, collect());
            $manual = $byEmployee->get($employee->id, collect())->groupBy('attendance_location_id');
            $candidateIds = $own->pluck('id')->merge($manual->keys())->unique();
            $allowed = [];
            foreach ($candidateIds as $id) {
                $location = $locations->get($id);
                if (! $location || ! $location->active || $location->requires_review || ! $offices->get($location->office_id)?->active) {
                    continue;
                }
                $isDefault = ! $location->assignment_only && $location->office_id === $employee->office_id;
                $overrides = $manual->get($id, collect());
                $checkIn = $overrides->isNotEmpty() ? $overrides->every(fn ($assignment) => $assignment->allow_check_in) : $isDefault;
                $checkOut = $overrides->isNotEmpty() ? $overrides->every(fn ($assignment) => $assignment->allow_check_out) : $isDefault;
                if (! $checkIn && ! $checkOut) {
                    continue;
                }
                $allowed[] = ['assignment' => $overrides->first(), 'location' => $location, 'source' => $isDefault ? 'office_default' : 'manual',
                    'permissions' => ['allow_check_in' => $checkIn, 'allow_check_out' => $checkOut]];
            }
            $defaultCount = count(array_filter($allowed, fn ($entry) => $entry['source'] === 'office_default'));
            $reviewCount = $own->where('requires_review', true)->count();
            $status = match (true) {
                ! $office => 'unassigned', ! $office->active => 'inactive', $own->isEmpty() => 'missing',
                $reviewCount > 0 => 'review', $own->where('active', true)->isEmpty() => 'inactive',
                $defaultCount === 0 => 'restricted', default => 'ready',
            };
            $result[$employee->id] = ['locations' => $allowed,
                'office_locations' => $office?->active ? $own->where('active', true)->where('requires_review', false)
                    ->map(fn (AttendanceLocation $location): array => ['id' => $location->id, 'name' => $location->name])->values()->all() : [],
                'default_office' => ['status' => $status,
                    'office_id' => $office?->id, 'office_code' => $office?->code, 'office_name' => $office?->name,
                    'default_count' => $defaultCount, 'additional_count' => count($allowed) - $defaultCount,
                    'allowed_count' => count($allowed), 'review_count' => $reviewCount]];
        }

        return $result;
    }
}
