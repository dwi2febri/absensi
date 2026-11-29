<?php

namespace App\Http\Middleware;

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
            abort_unless($request->is('logout'), 403, 'Akun admin pemantau hanya memiliki akses baca.');
        }

        return $next($request);
    }
}
