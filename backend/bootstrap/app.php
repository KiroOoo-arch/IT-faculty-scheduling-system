<?php

use App\Http\Controllers\HealthController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            // Registered outside the `web` session middleware stack so database
            // readiness stays reachable and returns a clean 503 even when
            // SESSION_DRIVER=database and the database is unavailable.
            Route::get('/up', [HealthController::class, 'show'])->name('health.readiness');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Prepend the fail-closed Track A demo DB guard globally so when
        // ITFSS_DEMO_MODE=true it executes before routing, sessions,
        // auth:sanctum, admin middleware, or any controller can touch the DB.
        $middleware->prepend(\App\Http\Middleware\EnforceDemoDatabaseTarget::class);

        // First-party SPA support: requests whose Origin matches a configured
        // stateful domain get the cookie/session stack, so a completed MFA
        // challenge can establish a browser session and not only a bearer
        // token. Bearer-token clients are unaffected.
        $middleware->statefulApi();

        // Trust only the exact reverse-proxy address(es) configured via
        // `config/trustedproxy.php` (TRUSTED_PROXIES), never wildcards.
        // Keeping `at` null lets Illuminate\Http\Middleware\TrustProxies read
        // the cached config cleanly; direct local dev leaves it null.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The SPA talks to this API over fetch(); several call sites do not
        // send an "Accept: application/json" header. Without this, Laravel
        // answers such requests the way it would answer a browser form post:
        // an unauthenticated call is redirected to the `login` route (which
        // lives behind auth itself, producing an endless redirect loop) and a
        // ValidationException is redirected `back()` to the SPA's own origin,
        // which the browser then blocks as a cross-origin redirect. Both
        // surface in the UI as an unhelpful "Failed to fetch" instead of a
        // 401/422 the frontend can read.
        $exceptions->shouldRenderJsonWhen(
            fn ($request, $e) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();


/**
 * bootstrap/app.php
 *
 * Configures the application bootstrapping:
 * - sets the app base path
 * - loads web, api, console routes
 * - defines middleware aliases like 'admin'
 */
