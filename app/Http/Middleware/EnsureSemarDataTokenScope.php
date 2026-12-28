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
        if ($token !== null && in_array(SemarDataApi::ABILITY, $token->abilities ?? [], true) && ! in_array('*', $token->abilities, true)) {
            abort_unless($request->isMethod('GET') && $request->routeIs('api.attendance-breakdown'), 403, 'Token ini hanya dapat membaca rekap breakdown.');
        }

        return $next($request);
    }
}
