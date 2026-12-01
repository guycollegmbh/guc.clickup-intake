<?php

use App\Http\Middleware\NoIndex;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outlook sidebar: own file, outside the web group (no session, E12).
        then: fn () => Route::group([], base_path('routes/outlook.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Caddy terminates TLS on the same host. Without this, URLs (e.g. the Microsoft redirect URI)
        // would be built with http:// and every client would look like 127.0.0.1 to the throttle.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        // Internal tool, never in search results.
        $middleware->append(NoIndex::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
