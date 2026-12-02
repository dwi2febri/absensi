<?php

namespace App\Http\Middleware;

use App\Models\EmployeeRequest;
use App\Services\Access;
use App\Services\ApplicationSettings;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [...parent::share($request), 'applicationAppearance' => fn () => app(ApplicationSettings::class)->appearance(), 'auth' => ['user' => $request->user()?->only('id', 'name', 'email', 'role', 'all_offices')], 'flash' => ['warning' => fn () => $request->session()->get('warning'), 'success' => fn () => $request->session()->get('success'), 'locationId' => fn () => $request->session()->get('saved_location_id')], 'serverDate' => now('Asia/Jakarta')->toDateString(), 'requestNotifications' => fn () => $this->requestNotifications($request)];
    }

    private function requestNotifications(Request $request): array
    {
        $user = $request->user();
        if (! $user || $user->role === 'pegawai') {
            return ['total' => 0, 'items' => []];
        }
        $pending = Access::scope(EmployeeRequest::query(), $user, 'employee_requests.office_id')->where('employee_requests.status', 'submitted');
        $byType = (clone $pending)->selectRaw('type, COUNT(*) AS total')->groupBy('type')->pluck('total', 'type');

        return [
            'total' => (clone $pending)->count(),
            'counts' => [
                'requests' => (int) $byType->except(['klaim', 'lembur'])->sum(),
                'claims' => (int) ($byType['klaim'] ?? 0),
                'overtime' => (int) ($byType['lembur'] ?? 0),
            ],
            'items' => $pending->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
                ->orderByDesc('employee_requests.id')->limit(8)
                ->get(['employee_requests.id', 'employee_requests.type', 'employee_requests.details', 'employee_requests.start_date', 'employee_requests.end_date', 'employee_requests.created_at', 'employees.name as employee_name', 'employees.nip'])
                ->map(fn ($item) => [
                    'id' => $item->id, 'employee_name' => $item->employee_name, 'nip' => $item->nip,
                    'type' => $item->type, 'leave_type_name' => $item->details['leave_type_name'] ?? null,
                    'start_date' => $item->start_date, 'end_date' => $item->end_date, 'created_at' => $item->created_at,
                ]),
        ];
    }
}
