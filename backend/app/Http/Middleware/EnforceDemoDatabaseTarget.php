<?php

namespace App\Http\Middleware;

use App\Exceptions\DemoDatabaseTargetException;
use App\Support\DemoDatabaseTargetGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global fail-closed Track A demo database guard middleware.
 *
 * Prepended to Laravel's global HTTP middleware stack in `bootstrap/app.php`
 * so it executes BEFORE routing, `StartSession`, `auth:sanctum`, `admin`,
 * `CoordinateSchedulingInputs`, or any controller can access PostgreSQL.
 *
 * When `ITFSS_DEMO_MODE` is not true, this middleware is a transparent no-op
 * preserving normal non-demo application compatibility. When `ITFSS_DEMO_MODE=true`,
 * every request must pass `DemoDatabaseTargetGuard::verify()` or fail closed
 * with HTTP 503 and a sanitized message carrying zero credentials or DSNs.
 */
final class EnforceDemoDatabaseTarget
{
    /** @var callable|null */
    private $verifier;

    public function __construct(?callable $verifier = null)
    {
        $this->verifier = $verifier;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! DemoDatabaseTargetGuard::isDemoModeEnabled()) {
            return $next($request);
        }

        try {
            if ($this->verifier !== null) {
                ($this->verifier)();
            } else {
                DemoDatabaseTargetGuard::verify(
                    DemoDatabaseTargetGuard::contextFromRuntime(requireExpectedUser: true)
                );
            }
        } catch (DemoDatabaseTargetException) {
            return response()->json([
                'message' => 'Service unavailable: Track A demo database target safety verification failed.',
            ], 503);
        }

        return $next($request);
    }
}
