<?php

namespace App\Http\Middleware;

use App\Services\FailedAccessAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditFailedAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        rescue(fn () => FailedAccessAudit::recordFailure($request, $response, $response->exception ?? null));

        return $response;
    }
}
