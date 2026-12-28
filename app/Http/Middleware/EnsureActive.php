<?php

namespace App\Http\Middleware;

use App\Models\EmployeeRequest;
use App\Services\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActive
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->active, 403, 'Akun tidak aktif.');
        if ($request->user()->employee) {
            abort_unless($request->user()->employee->active, 403, 'Pegawai tidak aktif.');
        }

        if ($request->user()->role === 'admin' && ! $request->isMethodSafe()) {
            $approval = $request->route('request');
            $flowDecision = $request->isMethod('POST') && $request->is('admin/requests/*/decision')
                && $approval instanceof EmployeeRequest && isset($approval->details['approval_flow'])
                && $request->user()->can('decide', $approval);
            $flowBulk = $request->isMethod('POST') && $request->is('admin/requests/approve-all')
                && Access::scope(EmployeeRequest::query(), $request->user())->where('approver_id', $request->user()->id)->where('status', 'submitted')
                    ->get(['details'])->contains(fn (EmployeeRequest $item) => isset($item->details['approval_flow']));
            abort_unless($request->is('logout') || $flowDecision || $flowBulk, 403, 'Akun admin pemantau hanya memiliki akses baca.');
        }

        return $next($request);
    }
}
