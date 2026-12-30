<?php

namespace Tests\Feature;

use App\Exceptions\DemoDatabaseTargetException;
use App\Http\Middleware\EnforceDemoDatabaseTarget;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Isolated tests for the global Track A demo database guard middleware.
 *
 * Verifies middleware registration order (prepended ahead of auth/routing)
 * and fail-closed HTTP 503 behavior without touching PostgreSQL.
 */
class DemoDatabaseGuardMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_ENV['ITFSS_DEMO_MODE'] = 'false';
        $_SERVER['ITFSS_DEMO_MODE'] = 'false';
        putenv('ITFSS_DEMO_MODE=false');
        parent::tearDown();
    }

    #[Test]
    public function it_is_registered_in_the_global_http_middleware_stack(): void
    {
        $kernel = $this->app->make(HttpKernelContract::class);
        $this->assertTrue(
            $kernel->hasMiddleware(EnforceDemoDatabaseTarget::class),
            'EnforceDemoDatabaseTarget must be prepended to global HTTP middleware so it runs before auth:sanctum and controllers.'
        );
    }

    #[Test]
    public function it_passes_through_when_demo_mode_is_disabled(): void
    {
        $_ENV['ITFSS_DEMO_MODE'] = 'false';
        $_SERVER['ITFSS_DEMO_MODE'] = 'false';
        putenv('ITFSS_DEMO_MODE=false');

        $nextCalled = false;
        $middleware = new EnforceDemoDatabaseTarget(static function (): void {
            throw new DemoDatabaseTargetException('Must not be called when demo mode is off.');
        });

        $response = $middleware->handle(Request::create('/api/legal', 'GET'), static function () use (&$nextCalled): Response {
            $nextCalled = true;

            return response()->json(['ok' => true], 200);
        });

        $this->assertTrue($nextCalled);
        $this->assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function it_fails_closed_with_sanitized_503_before_next_middleware_when_demo_mode_guard_fails(): void
    {
        $_ENV['ITFSS_DEMO_MODE'] = 'true';
        $_SERVER['ITFSS_DEMO_MODE'] = 'true';
        putenv('ITFSS_DEMO_MODE=true');

        $nextCalled = false;
        $middleware = new EnforceDemoDatabaseTarget(static function (): void {
            throw new DemoDatabaseTargetException('Synthetic secret=should-not-leak dsn=postgresql://x');
        });

        $response = $middleware->handle(Request::create('/api/login', 'POST'), static function () use (&$nextCalled): Response {
            $nextCalled = true;

            return response()->json(['ok' => true], 200);
        });

        $this->assertFalse($nextCalled, 'Downstream auth/controller must never run when demo DB verification fails.');
        $this->assertSame(503, $response->getStatusCode());
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('should-not-leak', $body);
        $this->assertStringNotContainsString('postgresql://', $body);
    }

    #[Test]
    public function it_blocks_api_route_before_auth_when_demo_mode_is_enabled_with_invalid_runtime_db(): void
    {
        $_ENV['ITFSS_DEMO_MODE'] = 'true';
        $_SERVER['ITFSS_DEMO_MODE'] = 'true';
        putenv('ITFSS_DEMO_MODE=true');

        // On SQLite test env with empty ITFSS_DEMO_EXPECTED_DB, global middleware
        // must fail closed with 503 before auth:sanctum can return 401 or query DB.
        $response = $this->getJson('/api/me');

        $response->assertStatus(503);
        $this->assertStringNotContainsString('scheduling_system', (string) $response->getContent());
    }
}
