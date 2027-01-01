<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * H-3: Real database readiness check on GET /up.
 *
 * Verifies that `/up` checks actual database connectivity with a minimal
 * `SELECT 1` query, returns 200 when reachable and 503 when unavailable,
 * disables caching, survives `SESSION_DRIVER=database` outages, and never
 * leaks credentials, hostnames, SQLSTATE codes, or raw exception messages.
 */
class HealthReadinessTest extends TestCase
{
    #[Test]
    public function readiness_returns_200_when_database_is_reachable(): void
    {
        $response = $this->getJson('/up');

        $response->assertStatus(200)
            ->assertExactJson([
                'status' => 'ok',
                'database' => 'connected',
            ]);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    #[Test]
    public function readiness_executes_minimal_select_1_probe(): void
    {
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andReturn([(object) ['1' => 1]]);

        DB::shouldReceive('connection')
            ->once()
            ->withNoArgs()
            ->andReturn($connection);

        $this->getJson('/up')
            ->assertStatus(200)
            ->assertExactJson([
                'status' => 'ok',
                'database' => 'connected',
            ]);
    }

    #[Test]
    public function readiness_returns_503_without_leaking_credentials_or_exception_details_when_database_is_unavailable(): void
    {
        Log::spy();

        $leakyError = 'SQLSTATE[08006] [7] connection to server at "db.internal" failed: password=supersecret-db-token user=itfss_prod_api';

        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new PDOException($leakyError));

        DB::shouldReceive('connection')
            ->once()
            ->withNoArgs()
            ->andReturn($connection);

        $response = $this->getJson('/up');

        $response->assertStatus(503)
            ->assertExactJson([
                'status' => 'unavailable',
                'database' => 'unavailable',
            ]);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('supersecret-db-token', $body);
        $this->assertStringNotContainsString('db.internal', $body);
        $this->assertStringNotContainsString('itfss_prod_api', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('PDOException', $body);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Database readiness check failed.', [
                'check' => 'database_readiness',
            ]);
    }

    #[Test]
    public function readiness_still_returns_clean_503_when_database_session_driver_is_configured(): void
    {
        config(['session.driver' => 'database']);

        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new PDOException('SQLSTATE[08006] server closed connection unexpectedly'));

        DB::shouldReceive('connection')
            ->atLeast()
            ->once()
            ->andReturn($connection);

        $this->get('/up')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'unavailable',
                'database' => 'unavailable',
            ]);
    }
}
