<?php

namespace App\Http\Middleware;

use App\Services\SemarDataApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSemarDataTokenScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if ($token !== null && array_intersect([SemarDataApi::ABILITY, SemarDataApi::DASHBOARD_ABILITY], $token->abilities ?? []) !== [] && ! in_array('*', $token->abilities, true)) {
            abort_unless($request->isMethod('GET') && $request->routeIs('api.attendance-breakdown', 'api.dashboard', 'api.dashboard.*'), 403, 'Token ini hanya dapat membaca endpoint data SEMAR.');
        }

        return $next($request);
    }
}
