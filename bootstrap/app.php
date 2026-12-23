<?php

use App\Http\Middleware\AuditFailedAccess;
use App\Http\Middleware\EnsureActive;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AuditFailedAccess::class);
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->alias(['active' => EnsureActive::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $code = $response->getStatusCode();
            if (in_array($code, [403, 404, 500, 502, 503, 504], true) && ! $request->is('api/*') && ! $request->expectsJson()
                && ($code < 500 || ! config('app.debug'))) {
                $pages = json_decode(file_get_contents(public_path('errors/messages.json')), true, 512, JSON_THROW_ON_ERROR);
                $response->setContent(view('errors.semar', ['code' => (string) $code, 'page' => $pages[$code]])->render());
                $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
                $response->headers->set('Cache-Control', 'no-store');

                return $response;
            }
            if ($response->getStatusCode() !== 419 || $request->is('api/*') || $request->expectsJson() || ! $request->hasSession()) {
                return $response;
            }
            $request->session()->flash('warning', 'Sesi halaman telah berakhir. Silakan masuk kembali atau ulangi tindakan Anda.');
            $target = $request->user() ? route('dashboard') : route('login');

            return $request->header('X-Inertia') ? Inertia::location($target) : redirect($target, 303);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
